<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpProtocolException;
use Strands\Mcp\McpTool;
use Strands\Mcp\McpToolsChangedHandler;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Models\CooperativeResponseBody;
use Strands\Support\Json;

use function Amp\delay;

final class CurrentMcpToolSubscriptionTest extends TestCase
{
    public function testHttpReceivesChangesWhileIdleAfterTheAcknowledgementDeadline(): void
    {
        $sendChange = new DeferredFuture();
        $refreshed = new DeferredFuture();
        $finish = new DeferredFuture();
        $stack = HandlerStack::create(new MockHandler([
            self::json(['id' => 1, 'result' => ['supportedVersions' => ['2026-07-28']]]),
            static function (RequestInterface $request, array $options) use ($sendChange, $finish): Response {
                $packet = Json::decodeObject((string) $request->getBody());
                self::assertSame('subscriptions/listen', $request->getHeaderLine('Mcp-Method'));
                self::assertSame(0, $options['timeout']);
                self::assertArrayNotHasKey('read_timeout', $options);
                self::assertSame(['toolsListChanged' => true], $packet['params']['notifications']);
                self::assertSame('2026-07-28', $packet['params']['_meta']['io.modelcontextprotocol/protocolVersion']);
                $id = (int) $packet['id'];
                $events = static function () use ($sendChange, $finish, $id): \Generator {
                    yield self::notification($id, 'notifications/subscriptions/acknowledged', ['notifications' => ['toolsListChanged' => true]]);
                    $sendChange->getFuture()->await();
                    delay(1.05);
                    yield self::notification($id + 100, 'notifications/tools/list_changed');
                    yield self::notification($id, 'notifications/tools/list_changed');
                    $finish->getFuture()->await();
                };

                return new Response(200, ['Content-Type' => 'text/event-stream'], new CooperativeResponseBody(
                    new ReadableIterableStream($events()),
                ));
            },
            self::json(['id' => 3, 'result' => ['tools' => [self::tool('before')]]]),
            self::json(['id' => 4, 'result' => ['tools' => [self::tool('after')]]]),
        ]));
        $handler = $this->expectRefresh($refreshed);
        $client = new TransportMcpClient(
            new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack])),
            new McpClientConfig(onToolsChanged: $handler, startupTimeoutSeconds: 1),
        );
        try {
            $client->connect();
            self::assertSame('before', $client->listTools()[0]->name);
            $sendChange->complete();
            $refreshed->getFuture()->await(new TimeoutCancellation(3));
            self::assertSame('after', $client->cachedTools()[0]->name);
        } finally {
            $client->close();
            if (!$sendChange->isComplete()) {
                $sendChange->complete();
            }
            $finish->complete();
        }
    }

    public function testSubscriptionRejectionFailsInitialization(): void
    {
        $stack = HandlerStack::create(new MockHandler([
            self::json(['id' => 1, 'result' => ['supportedVersions' => ['2026-07-28']]]),
            self::json(['id' => 2, 'error' => ['code' => -32602, 'message' => 'Rejected filter']]),
        ]));
        $client = new TransportMcpClient(
            new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack])),
            new McpClientConfig(onToolsChanged: $this->createStub(McpToolsChangedHandler::class)),
        );
        try {
            $client->connect();
            self::fail('An unacknowledged subscription initialized the connection.');
        } catch (McpProtocolException $error) {
            self::assertSame(-32602, $error->jsonRpcCode);
            self::assertFalse($client->isInitialized());
        } finally {
            $client->close();
        }
    }

    public function testStdioRoutesTheSubscriptionBesideOtherRequests(): void
    {
        $server = <<<'PHP'
            function readRequest(): array {
                return json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            }
            function send(array $message): void {
                echo json_encode(['jsonrpc' => '2.0'] + $message, JSON_THROW_ON_ERROR), "\n";
                fflush(STDOUT);
            }
            function tool(string $name): array {
                return ['name' => $name, 'inputSchema' => ['type' => 'object']];
            }
            $discovery = readRequest();
            send(['id' => $discovery['id'], 'result' => ['supportedVersions' => ['2026-07-28']]]);
            $watch = readRequest();
            if ($watch['method'] !== 'subscriptions/listen') {
                exit(1);
            }
            $meta = ['io.modelcontextprotocol/subscriptionId' => $watch['id']];
            send(['method' => 'notifications/subscriptions/acknowledged', 'params' => [
                'notifications' => ['toolsListChanged' => true], '_meta' => $meta,
            ]]);
            $list = readRequest();
            send(['id' => $list['id'], 'result' => ['tools' => [tool('before')]]]);
            $trigger = readRequest();
            send(['id' => $trigger['id'], 'result' => ['content' => [['type' => 'text', 'text' => 'trigger']]]]);
            send(['method' => 'notifications/tools/list_changed', 'params' => ['_meta' => $meta]]);
            $refresh = readRequest();
            send(['id' => $refresh['id'], 'result' => ['tools' => [tool('after')]]]);
            send(['id' => $watch['id'], 'result' => (object) []]);
            PHP;
        $refreshed = new DeferredFuture();
        $client = new TransportMcpClient(
            new StdioMcpTransport(PHP_BINARY, ['-r', $server], timeoutSeconds: 3),
            new McpClientConfig(onToolsChanged: $this->expectRefresh($refreshed), startupTimeoutSeconds: 3),
        );
        try {
            $client->connect();
            self::assertSame('before', $client->listTools()[0]->name);
            self::assertFalse($client->callTool('trigger', [])->isError);
            $refreshed->getFuture()->await(new TimeoutCancellation(3));
            self::assertSame('after', $client->cachedTools()[0]->name);
        } finally {
            $client->close();
        }
    }

    /** @param DeferredFuture<null> $refreshed */
    private function expectRefresh(DeferredFuture $refreshed): McpToolsChangedHandler
    {
        $handler = $this->createMock(McpToolsChangedHandler::class);
        $handler->expects(self::once())->method('handle')->willReturnCallback(
            static function (array $old, array $new) use ($refreshed): void {
                self::assertSame(['before'], $old);
                self::assertSame(['after'], array_map(static fn (McpTool $tool): string => $tool->name, $new));
                $refreshed->complete();
            },
        );

        return $handler;
    }

    /** @param array<string, mixed> $message */
    private static function json(array $message): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], Json::encode(['jsonrpc' => '2.0'] + $message));
    }

    /** @param array<string, mixed> $params */
    private static function notification(int $id, string $method, array $params = []): string
    {
        return 'data: ' . Json::encode([
            'jsonrpc' => '2.0', 'method' => $method, 'params' => $params + [
                '_meta' => ['io.modelcontextprotocol/subscriptionId' => $id],
            ],
        ]) . "\n\n";
    }

    /** @return array<string, mixed> */
    private static function tool(string $name): array
    {
        return ['name' => $name, 'inputSchema' => ['type' => 'object']];
    }
}
