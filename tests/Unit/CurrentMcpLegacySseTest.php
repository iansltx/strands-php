<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredFuture;
use Amp\Pipeline\Queue;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Mcp\McpConnectionException;
use Strands\Mcp\McpRequestOptions;
use Strands\Mcp\SseMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Models\CooperativeResponseBody;
use Strands\Support\Json;

use function Amp\async;

final class CurrentMcpLegacySseTest extends TestCase
{
    public function testLegacyHandshakeUsesTheAdvertisedPostPathAndRepliesArriveOnTheGetStream(): void
    {
        $events = new Queue();
        $events->pushAsync("event: endpoint\r\ndata: /messages?session_id=abc\r\n\r\n");
        $seen = [];
        $post = static function (RequestInterface $request) use ($events, &$seen): Response {
            self::assertSame('POST', $request->getMethod());
            self::assertSame('https://mcp.example/messages?session_id=abc', (string) $request->getUri());
            self::assertSame('Bearer test', $request->getHeaderLine('Authorization'));
            $packet = Json::decodeObject((string) $request->getBody());
            $seen[] = $packet['method'];
            if (isset($packet['id'])) {
                $result = $packet['method'] === 'initialize'
                    ? ['protocolVersion' => '2024-11-05', 'instructions' => 'Legacy SSE']
                    : ['tools' => [['name' => 'lookup']]];
                $events->pushAsync(self::event(['jsonrpc' => '2.0', 'id' => $packet['id'], 'result' => $result]));
            }

            return new Response(202);
        };
        $mock = new MockHandler([
            static function (RequestInterface $request) use ($events): Response {
                self::assertSame('GET', $request->getMethod());
                self::assertSame('https://mcp.example/sse', (string) $request->getUri());
                self::assertSame('text/event-stream', $request->getHeaderLine('Accept'));
                self::assertSame('Bearer test', $request->getHeaderLine('Authorization'));

                return self::stream($events->iterate());
            },
            $post, $post, $post,
        ]);
        $transport = new SseMcpTransport('https://mcp.example/sse', new Client(['handler' => HandlerStack::create($mock)]), [
            'Authorization' => 'Bearer test',
        ]);
        $client = new TransportMcpClient($transport);
        try {
            self::assertSame('Legacy SSE', $client->initialize()->instructions);
            self::assertSame('lookup', $client->listTools()[0]->name);
            self::assertSame(['initialize', 'notifications/initialized', 'tools/list'], $seen);
        } finally {
            $client->close();
            $events->complete();
        }
    }

    public function testConcurrentPostsShareTheGetStreamAndKeepTheirProgressAndOutOfOrderReplies(): void
    {
        $events = new Queue();
        $events->pushAsync("event: endpoint\ndata: /messages\n\n");
        $progress = [];
        $firstSent = new DeferredFuture();
        $postFirst = static function (RequestInterface $request) use ($firstSent): Response {
            $packet = Json::decodeObject((string) $request->getBody());
            self::assertSame('first', $request->getHeaderLine('X-Call'));
            $firstSent->complete($packet['id']);

            return new Response(202);
        };
        $postSecond = static function (RequestInterface $request) use ($events, $firstSent): Response {
            $packet = Json::decodeObject((string) $request->getBody());
            self::assertSame('second', $request->getHeaderLine('X-Call'));
            $events->pushAsync(self::event([
                'jsonrpc' => '2.0', 'method' => 'notifications/progress',
                'params' => ['progressToken' => 'first', 'progress' => 1],
            ]));
            $events->pushAsync(self::event(['jsonrpc' => '2.0', 'id' => $packet['id'], 'result' => ['reply' => 2]]));
            $events->pushAsync(self::event(['jsonrpc' => '2.0', 'id' => $firstSent->getFuture()->await(), 'result' => ['reply' => 1]]));

            return new Response(202);
        };
        $mock = new MockHandler([self::stream($events->iterate()), $postFirst, $postSecond]);
        $transport = new SseMcpTransport('https://mcp.example/sse', new Client(['handler' => HandlerStack::create($mock)]));
        try {
            $first = async(static function () use ($transport, &$progress): array {
                return $transport->requestWithOptions('tools/call', ['_meta' => ['progressToken' => 'first']], new McpRequestOptions(
                    1_000,
                    ['X-Call' => 'first'],
                    onProgress: static function (array $message) use (&$progress): void {
                        $progress[] = $message['progress'];
                    },
                ));
            });
            $firstSent->getFuture()->await();
            $second = async(static fn (): array => $transport->requestWithOptions('tools/call', [], new McpRequestOptions(
                1_000,
                ['X-Call' => 'second'],
            )));

            self::assertSame(['reply' => 2], $second->await());
            self::assertSame(['reply' => 1], $first->await());
            self::assertSame([1], $progress);
        } finally {
            $transport->close();
            $events->complete();
        }
    }

    public function testRejectsCrossOriginPostEndpointBeforeSendingCredentials(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            self::stream(["event: endpoint\ndata: //other.example/messages\n\n"]),
        ]));
        $stack->push(Middleware::history($history));
        $transport = new SseMcpTransport('https://mcp.example/sse', new Client(['handler' => $stack]), [
            'Authorization' => 'Bearer test',
        ]);
        try {
            $transport->request('ping');
            self::fail('Expected the cross-origin endpoint to fail.');
        } catch (McpConnectionException $error) {
            self::assertSame('MCP SSE advertised a POST endpoint outside its origin.', $error->getMessage());
            self::assertIsArray($history);
            self::assertCount(1, $history);
            self::assertSame('GET', $history[0]['request']->getMethod());
        } finally {
            $transport->close();
        }
    }

    /** @param iterable<string> $events */
    private static function stream(iterable $events): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], new CooperativeResponseBody(new ReadableIterableStream($events)));
    }

    /** @param array<string, mixed> $packet */
    private static function event(array $packet): string
    {
        return "event: message\ndata: " . Json::encode($packet) . "\n\n";
    }
}
