<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredFuture;
use Amp\Pipeline\Queue;
use Amp\TimeoutCancellation;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpTool;
use Strands\Mcp\McpToolsChangedHandler;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Models\CooperativeResponseBody;
use Strands\Support\Json;

final class CurrentMcpIdleNotificationsTest extends TestCase
{
    public function testIdleStdioChangesRefreshAndNotifyWithoutAClientRequest(): void
    {
        $script = <<<'PHP'
            $read = static fn (): array => json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $send = static function (array $packet): void {
                echo json_encode(['jsonrpc' => '2.0'] + $packet), "\n";
                fflush(STDOUT);
            };
            $init = $read();
            $send(['id' => $init['id'], 'result' => ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => ['listChanged' => true]]]]);
            $read();
            $list = $read();
            $send(['id' => $list['id'], 'result' => ['tools' => [['name' => 'old_tool']]]]);
            usleep(70000);
            $send(['method' => 'notifications/tools/list_changed']);
            $refresh = $read();
            $send(['id' => $refresh['id'], 'result' => ['tools' => [['name' => 'new_tool']]]]);
            while (fgets(STDIN) !== false) {}
            PHP;
        $updated = new DeferredFuture();
        $observer = $this->createMock(McpToolsChangedHandler::class);
        $observer->expects(self::once())->method('handle')->willReturnCallback(static function (array $previous, array $tools) use ($updated): void {
            $updated->complete([$previous, self::names(array_values($tools))]);
        });
        $stdio = new StdioMcpTransport(PHP_BINARY, ['-r', $script], timeoutSeconds: 2);
        $client = new TransportMcpClient($stdio, new McpClientConfig(requestTimeoutSeconds: 2, onToolsChanged: $observer, useServerDiscovery: false));
        try {
            self::assertSame(['old_tool'], self::names($client->listTools()));
            self::assertSame([['old_tool'], ['new_tool']], $updated->getFuture()->await(new TimeoutCancellation(2)));
            self::assertSame(['new_tool'], self::names($client->cachedTools()));
        } finally {
            $client->close();
        }
    }

    public function testLegacyHttpReceivesIdleNotificationsAndResumesFromTheLastEventId(): void
    {
        /** @var Queue<string> $tail */
        $tail = new Queue();
        $secondStream = new ReadableIterableStream($tail->iterate());
        $readers = [];
        $toolLists = 0;
        $serve = static function (RequestInterface $request) use (&$readers, &$toolLists, $tail, $secondStream): Response {
            if ($request->getMethod() === 'GET') {
                $readers[] = $request;
                if (count($readers) === 1) {
                    return new Response(200, ['Content-Type' => 'text/event-stream'], self::notification('first-event'));
                }
                $tail->pushAsync(self::notification('second-event'));
                return new Response(200, ['Content-Type' => 'text/event-stream'], new CooperativeResponseBody($secondStream));
            }
            if ($request->getMethod() === 'DELETE') {
                return new Response(204);
            }
            $packet = Json::decodeObject((string) $request->getBody());
            return match ($packet['method']) {
                'initialize' => self::response($packet['id'], [
                    'protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => ['listChanged' => true]],
                ], ['Mcp-Session-Id' => 'legacy-session']),
                'notifications/initialized' => new Response(202),
                'tools/list' => self::response($packet['id'], ['tools' => [['name' => 'tool_' . ++$toolLists]]]),
                default => throw new \UnexpectedValueException('Unexpected request from the MCP client.'),
            };
        };
        $http = new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, 8, $serve)))]);
        $refreshed = new DeferredFuture();
        $changed = [];
        $observer = $this->createMock(McpToolsChangedHandler::class);
        $observer->expects(self::exactly(2))->method('handle')->willReturnCallback(static function (array $before, array $tools) use (&$changed, $refreshed): void {
            $changed[] = [$before, self::names(array_values($tools))];
            if (count($changed) === 2) {
                $refreshed->complete();
            }
        });
        $transport = new HttpMcpTransport('https://mcp.example.test/rpc', $http, ['Authorization' => 'Bearer test'], timeoutSeconds: 2);
        $client = new TransportMcpClient($transport, new McpClientConfig(onToolsChanged: $observer, useServerDiscovery: false));
        try {
            $client->initialize();
            $refreshed->getFuture()->await(new TimeoutCancellation(2));
            self::assertCount(2, $readers);
            self::assertSame('', $readers[0]->getHeaderLine('Last-Event-ID'));
            self::assertSame('first-event', $readers[1]->getHeaderLine('Last-Event-ID'));
            foreach ($readers as $request) {
                self::assertSame('https://mcp.example.test/rpc', (string) $request->getUri());
                self::assertSame('legacy-session', $request->getHeaderLine('Mcp-Session-Id'));
                self::assertSame('2025-11-25', $request->getHeaderLine('Mcp-Protocol-Version'));
                self::assertSame('text/event-stream', $request->getHeaderLine('Accept'));
                self::assertSame('Bearer test', $request->getHeaderLine('Authorization'));
            }
            self::assertSame([[[], ['tool_1']], [['tool_1'], ['tool_2']]], $changed);
            self::assertSame(['tool_2'], self::names($client->cachedTools()));
        } finally {
            $client->close();
            $tail->complete();
        }
    }

    /**
     * @param list<mixed> $tools
     * @return list<string>
     */
    private static function names(array $tools): array
    {
        return array_map(static function (mixed $tool): string {
            self::assertInstanceOf(McpTool::class, $tool);
            return $tool->name;
        }, $tools);
    }

    private static function notification(string $id): string
    {
        return "id: $id\ndata: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/tools/list_changed\"}\n\n";
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    private static function response(int $id, array $payload, array $headers = []): Response
    {
        return new Response(200, $headers, Json::encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $payload]));
    }
}
