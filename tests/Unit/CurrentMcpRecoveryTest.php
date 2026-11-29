<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpCancellationToken;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpConnectionLostException;
use Strands\Mcp\McpTaskCancelledException;
use Strands\Mcp\McpTaskExecutionConfig;
use Strands\Mcp\McpTaskRequestOptions;
use Strands\Mcp\McpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Models\CooperativeResponseBody;
use Strands\Support\Json;

use function Amp\async;

final class CurrentMcpRecoveryTest extends TestCase
{
    #[DataProvider('reconnectSettings')]
    public function testExpiredLegacyHttpSessionOnlyReplaysAToolWhenEnabled(bool $autoReconnect): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            self::initialized(1, 'old'),
            new Response(202),
            new Response(404),
            self::initialized(3, 'new'),
            new Response(202),
            new Response(200, [], Json::encode([
                'jsonrpc' => '2.0', 'id' => 4, 'result' => ['content' => [['type' => 'text', 'text' => 'recovered']]],
            ])),
        ]));
        $stack->push(Middleware::history($history));
        $client = new TransportMcpClient(
            new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack])),
            new McpClientConfig(useServerDiscovery: false, autoReconnect: $autoReconnect),
        );
        try {
            $result = $client->callTool('lookup', ['example' => true]);
            self::assertTrue($autoReconnect);
            self::assertSame('recovered', $result->content[0]->toArray()['text']);
        } catch (McpConnectionLostException $error) {
            self::assertFalse($autoReconnect);
            self::assertSame('The MCP HTTP session expired.', $error->getMessage());
        }

        self::assertIsArray($history);
        self::assertCount($autoReconnect ? 6 : 3, $history);
        self::assertSame('old', $history[2]['request']->getHeaderLine('Mcp-Session-Id'));
        if ($autoReconnect) {
            self::assertFalse($history[3]['request']->hasHeader('Mcp-Session-Id'));
            self::assertSame('new', $history[5]['request']->getHeaderLine('Mcp-Session-Id'));
            $retried = Json::decodeObject((string) $history[5]['request']->getBody());
            self::assertSame('tools/call', $retried['method']);
            self::assertSame(['example' => true], $retried['params']['arguments']);
        }
    }

    /** @return iterable<array{bool}> */
    public static function reconnectSettings(): iterable
    {
        yield 'explicit opt-in' => [true];
        yield 'default' => [false];
    }

    public function testConcurrentCallsRebuildOneDroppedSession(): void
    {
        $release = new DeferredFuture();
        $transport = new class ($release) implements McpTransport {
            public int $connections = 0;
            private int $dropped = 0;

            /** @param DeferredFuture<null> $release */
            public function __construct(private readonly DeferredFuture $release)
            {
            }

            public function request(string $method, array $params = []): array
            {
                if ($method === 'server/discover') {
                    $this->connections++;
                    return ['supportedVersions' => ['2026-07-28']];
                }
                if ($this->connections === 1) {
                    if (++$this->dropped === 2) {
                        $this->release->complete();
                    }
                    $this->release->getFuture()->await();
                    throw new McpConnectionLostException('closed');
                }

                return ['content' => [['type' => 'text', 'text' => $params['name']]]];
            }
        };
        $client = new TransportMcpClient($transport, new McpClientConfig(autoReconnect: true));
        $client->connect();
        $first = async(static fn () => $client->callTool('first', []));
        $second = async(static fn () => $client->callTool('second', []));
        $timeout = new TimeoutCancellation(2);
        self::assertSame('first', $first->await($timeout)->content[0]->toArray()['text']);
        self::assertSame('second', $second->await($timeout)->content[0]->toArray()['text']);
        self::assertSame(2, $transport->connections);
    }

    public function testCancellingAnOutstandingModernTaskRequestStopsItsResponseStream(): void
    {
        $started = new DeferredFuture();
        $release = new DeferredFuture();
        $chunks = static function () use ($started, $release): \Generator {
            yield ": task still pending\n\n";
            $started->complete();
            $release->getFuture()->await();
        };
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], Json::encode([
                'jsonrpc' => '2.0', 'id' => 1,
                'result' => [
                    'supportedVersions' => ['2026-07-28'],
                    'capabilities' => ['extensions' => [TransportMcpClient::TASKS_EXTENSION => (object) []]],
                ],
            ])),
            new Response(200, ['Content-Type' => 'text/event-stream'], new CooperativeResponseBody(new ReadableIterableStream($chunks()))),
        ]));
        $stack->push(Middleware::history($history));
        $client = new TransportMcpClient(
            new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack])),
            new McpClientConfig(taskExecution: new McpTaskExecutionConfig()),
        );
        $token = new McpCancellationToken();
        $request = async(static fn () => $client->getTask('task', new McpTaskRequestOptions(1_000, $token)));
        $deadline = new TimeoutCancellation(2);
        try {
            $started->getFuture()->await($deadline);
            $token->cancel();
            $request->await($deadline);
            self::fail('Expected the active task request to stop.');
        } catch (McpTaskCancelledException) {
            self::assertIsArray($history);
            self::assertCount(2, $history);
            self::assertSame('tasks/get', $history[1]['request']->getHeaderLine('Mcp-Method'));
        } finally {
            $release->complete();
            $client->close();
        }
    }

    private static function initialized(int $id, string $session): Response
    {
        return new Response(200, ['Mcp-Session-Id' => $session], Json::encode([
            'jsonrpc' => '2.0', 'id' => $id, 'result' => ['protocolVersion' => '2025-11-25'],
        ]));
    }
}
