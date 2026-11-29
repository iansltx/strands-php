<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredFuture;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpCancellationToken;
use Strands\Mcp\McpConnectionException;
use Strands\Mcp\McpRequestCancelledException;
use Strands\Mcp\McpRequestOptions;
use Strands\Mcp\TransportMcpClient;
use Strands\Models\CooperativeResponseBody;
use Strands\Support\Json;

use function Amp\async;
use function Amp\delay;

final class CurrentMcpHttpStreamingTest extends TestCase
{
    public function testMatchingProgressIsDeliveredBeforeTheFinalEventAndExtendsTheIdleTimeout(): void
    {
        $continue = new DeferredFuture();
        $progress = [];
        $mock = new MockHandler([static function (RequestInterface $request) use ($continue): Response {
            $packet = Json::decodeObject((string) $request->getBody());
            $chunks = static function () use ($packet, $continue): \Generator {
                yield "\xef\xbb\xbfevent: message\r\n";
                yield self::event('someone-else', 99);
                delay(0.08);
                yield "id: progress-1\r";
                yield "\ndata: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/progress\",\r\n";
                yield "data: \"params\":{\"progressToken\":\"request\",\"progress\":1}}\r\n\r";
                yield "\n";
                $continue->getFuture()->await();
                delay(0.08);
                yield 'data: ' . Json::encode(['jsonrpc' => '2.0', 'id' => $packet['id'], 'result' => ['ready' => true]]) . "\n\n";
            };

            return self::stream($chunks());
        }]);
        $transport = new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => HandlerStack::create($mock)]));

        try {
            self::assertSame(['ready' => true], $transport->requestWithOptions(
                'tools/call',
                ['_meta' => ['progressToken' => 'request']],
                new McpRequestOptions(
                    135,
                    resetTimeoutOnProgress: true,
                    maxTotalTimeoutMilliseconds: 500,
                    onProgress: static function (array $message) use (&$progress, $continue): void {
                        $progress[] = $message['progress'];
                        $continue->complete();
                    },
                ),
            ));
        } finally {
            if (!$continue->isComplete()) {
                $continue->complete();
            }
        }
        self::assertSame([1], $progress);
        self::assertSame([], $transport->drainNotifications());
    }

    public function testProgressNeverExtendsTheOverallDeadline(): void
    {
        $mock = new MockHandler([self::stream((static function (): \Generator {
            for ($progress = 1; $progress <= 20; $progress++) {
                yield self::event('request', $progress);
                delay(0.015);
            }
        })())]);
        $transport = new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => HandlerStack::create($mock)]));
        $progress = [];
        try {
            $transport->requestWithOptions('tools/call', ['_meta' => ['progressToken' => 'request']], new McpRequestOptions(
                100,
                resetTimeoutOnProgress: true,
                maxTotalTimeoutMilliseconds: 65,
                onProgress: static function (array $message) use (&$progress): void {
                    $progress[] = $message['progress'];
                },
            ));
            self::fail('Expected an expired overall deadline.');
        } catch (McpConnectionException $error) {
            self::assertSame('Timed out waiting for MCP HTTP response.', $error->getMessage());
            self::assertNotEmpty($progress);
            self::assertLessThan(20, count($progress));
        }
    }

    public function testLegacyHandshakeKeepsTheSessionVersionAndTerminatesTheSession(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(400),
            self::resultResponse(2, ['protocolVersion' => '2025-11-25', 'instructions' => 'Legacy'], ['Mcp-Session-Id' => 'session-123']),
            new Response(202),
            self::resultResponse(3, ['tools' => []]),
            new Response(204),
        ]));
        $stack->push(Middleware::history($history));
        $client = new TransportMcpClient(new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack])));

        self::assertSame('Legacy', $client->initialize()->instructions);
        self::assertSame([], $client->listTools());
        $client->close();

        self::assertIsArray($history);
        self::assertCount(5, $history);
        self::assertFalse($history[0]['request']->hasHeader('Mcp-Session-Id'));
        self::assertFalse($history[1]['request']->hasHeader('Mcp-Session-Id'));
        $legacy = json_decode((string) $history[1]['request']->getBody(), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $legacy->params->capabilities);
        foreach (array_slice($history, 2) as $exchange) {
            self::assertSame('session-123', $exchange['request']->getHeaderLine('Mcp-Session-Id'));
            self::assertSame('2025-11-25', $exchange['request']->getHeaderLine('Mcp-Protocol-Version'));
        }
        self::assertSame('DELETE', $history[4]['request']->getMethod());
    }

    public function testModernCallsCarryDiscoveryIdentityAndPerRequestRoutingWithoutTheTaskExtension(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            self::resultResponse(1, [
                'supportedVersions' => ['2026-07-28', '2025-11-25'],
                '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'stateless', 'version' => '1']],
            ]),
            self::resultResponse(2, ['content' => [['type' => 'text', 'text' => 'hello']]]),
        ]));
        $stack->push(Middleware::history($history));
        $client = new TransportMcpClient(new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack]), [
            'mcp-name' => 'stale',
        ]));

        self::assertSame('stateless', $client->initialize()->serverInfo['name']);
        self::assertFalse($client->callTool('lookup', [])->isError);
        $client->close();

        self::assertIsArray($history);
        self::assertCount(2, $history);
        foreach ($history as $exchange) {
            self::assertSame('2026-07-28', $exchange['request']->getHeaderLine('Mcp-Protocol-Version'));
            self::assertFalse($exchange['request']->hasHeader('Mcp-Session-Id'));
            $packet = json_decode((string) $exchange['request']->getBody(), flags: JSON_THROW_ON_ERROR);
            $meta = $packet->params->_meta;
            self::assertSame('2026-07-28', $meta->{'io.modelcontextprotocol/protocolVersion'});
            self::assertSame('strands-php', $meta->{'io.modelcontextprotocol/clientInfo'}->name);
            self::assertSame([], get_object_vars($meta->{'io.modelcontextprotocol/clientCapabilities'}));
        }
        self::assertSame('server/discover', $history[0]['request']->getHeaderLine('Mcp-Method'));
        self::assertSame('tools/call', $history[1]['request']->getHeaderLine('Mcp-Method'));
        self::assertSame(['lookup'], $history[1]['request']->getHeader('Mcp-Name'));
        $toolCall = json_decode((string) $history[1]['request']->getBody(), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $toolCall->params->arguments);
    }

    public function testCancellingAnActiveLegacyStreamSendsItsRequestIdAndKeepsTheSessionUsable(): void
    {
        $waiting = new DeferredFuture();
        $finish = new DeferredFuture();
        $history = [];
        $mock = new MockHandler([
            self::stream((static function () use ($waiting, $finish): \Generator {
                yield ": keepalive\n\n";
                $waiting->complete();
                $finish->getFuture()->await();
            })()),
            new Response(202),
            self::resultResponse(2, ['alive' => true]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $transport = new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack]));
        $token = new McpCancellationToken();
        $request = async(static fn (): array => $transport->requestWithOptions('tools/call', [], new McpRequestOptions(
            1_000,
            cancellation: $token,
        )));

        try {
            $waiting->getFuture()->await();
            $token->cancel();
            $request->await();
            self::fail('Expected the active request to be cancelled.');
        } catch (McpRequestCancelledException) {
            self::assertIsArray($history);
            self::assertCount(2, $history);
            $original = Json::decodeObject((string) $history[0]['request']->getBody());
            $cancel = Json::decodeObject((string) $history[1]['request']->getBody());
            self::assertSame('notifications/cancelled', $cancel['method']);
            self::assertSame($original['id'], $cancel['params']['requestId']);
            self::assertSame(['alive' => true], $transport->request('ping'));
        } finally {
            $finish->complete();
        }
    }

    private static function event(string $token, int $progress): string
    {
        return 'data: ' . Json::encode([
            'jsonrpc' => '2.0', 'method' => 'notifications/progress',
            'params' => ['progressToken' => $token, 'progress' => $progress],
        ]) . "\r\n\r\n";
    }

    /** @param iterable<string> $chunks */
    private static function stream(iterable $chunks): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], new CooperativeResponseBody(new ReadableIterableStream($chunks)));
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, string> $headers
     */
    private static function resultResponse(int $id, array $result, array $headers = []): Response
    {
        return new Response(200, $headers, Json::encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]));
    }
}
