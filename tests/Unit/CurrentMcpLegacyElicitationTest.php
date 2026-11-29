<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredFuture;
use Amp\Pipeline\Queue;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpElicitationHandler;
use Strands\Mcp\McpElicitationRequest;
use Strands\Mcp\McpElicitationResult;
use Strands\Mcp\SseMcpTransport;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Models\CooperativeResponseBody;
use Strands\Support\Json;

final class CurrentMcpLegacyElicitationTest extends TestCase
{
    public function testStdioRepliesToAFormRequestWithAConcurrentMatchingRequestId(): void
    {
        $script = <<<'PHP'
            $read = static fn (): array => json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $send = static function (array $packet): void {
                echo json_encode(['jsonrpc' => '2.0'] + $packet), "\n";
                fflush(STDOUT);
            };
            $init = $read();
            $send(['id' => $init['id'], 'result' => ['protocolVersion' => '2025-11-25']]);
            $ready = $read();
            $call = $read();
            $send(['id' => $call['id'], 'method' => 'elicitation/create', 'params' => [
                'message' => 'Who are you?', 'requestedSchema' => ['type' => 'object'],
            ]]);
            $reply = $read();
            $caps = $init['params']['capabilities']['elicitation'];
            $correct = isset($caps['form'], $caps['url']) && $ready['method'] === 'notifications/initialized'
                && $reply['id'] === $call['id'] && $reply['result']['action'] === 'accept';
            $send(['id' => $call['id'], 'result' => ['content' => [[
                'type' => 'text', 'text' => $correct ? $reply['result']['content']['name'] : 'invalid reply',
            ]]]]);
            while (fgets(STDIN) !== false) {}
            PHP;
        $handler = $this->createMock(McpElicitationHandler::class);
        $handler->expects(self::once())->method('handle')->willReturnCallback(static function (McpElicitationRequest $request): McpElicitationResult {
            self::assertSame('form', $request->mode());
            self::assertSame('Who are you?', $request->message);
            self::assertSame(['type' => 'object'], $request->requestedSchema());

            return McpElicitationResult::accept(['name' => 'Ada']);
        });
        $transport = new StdioMcpTransport(PHP_BINARY, ['-r', $script], timeoutSeconds: 2);
        $mcp = new TransportMcpClient($transport, self::config($handler));
        try {
            $result = $mcp->callTool('get_name', []);
            self::assertSame('Ada', $result->content[0]->toArray()['text']);
        } finally {
            $mcp->close();
        }
    }

    public function testStreamableHttpPostsTheElicitationReplyOnTheNegotiatedSession(): void
    {
        /** @var Queue<string> $events */
        $events = new Queue();
        $activeCall = new DeferredFuture();
        $http = self::client([
            self::resultResponse(1, ['protocolVersion' => '2025-11-25'], ['Mcp-Session-Id' => 'session']),
            new Response(202),
            static function (RequestInterface $request) use ($events, $activeCall): Response {
                $packet = Json::decodeObject((string) $request->getBody());
                $activeCall->complete($packet['id']);
                $events->pushAsync(self::question($packet['id']));
                return self::stream($events);
            },
            static function (RequestInterface $request) use ($events, $activeCall): Response {
                $id = $activeCall->getFuture()->await();
                self::assertSame('POST', $request->getMethod());
                self::assertSame('session', $request->getHeaderLine('Mcp-Session-Id'));
                self::assertSame('2025-11-25', $request->getHeaderLine('Mcp-Protocol-Version'));
                self::assertSame(
                    ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['action' => 'accept', 'content' => ['name' => 'Ada']]],
                    Json::decodeObject((string) $request->getBody())
                );
                $events->pushAsync(self::textResult($id, 'Ada'));
                return new Response(202);
            },
            new Response(204),
        ]);
        $handler = $this->createMock(McpElicitationHandler::class);
        $handler->expects(self::once())->method('handle')->willReturn(McpElicitationResult::accept(['name' => 'Ada']));
        $mcp = new TransportMcpClient(new HttpMcpTransport('https://mcp.example.test', $http, timeoutSeconds: 2), self::config($handler));
        try {
            self::assertSame('Ada', $mcp->callTool('get_name', [])->content[0]->toArray()['text']);
        } finally {
            $mcp->close();
            $events->complete();
        }
    }

    public function testLegacySseCanDeclineAUrlRequestThroughItsNegotiatedPostEndpoint(): void
    {
        /** @var Queue<string> $events */
        $events = new Queue();
        $events->pushAsync("event: endpoint\ndata: /messages\n\n");
        $http = self::client([
            self::stream($events),
            static function (RequestInterface $request) use ($events): Response {
                $packet = Json::decodeObject((string) $request->getBody());
                $events->pushAsync(self::event(['id' => $packet['id'], 'result' => ['protocolVersion' => '2025-11-25']]));
                return new Response(202);
            },
            new Response(202),
            static function () use ($events): Response {
                $events->pushAsync(self::event(['id' => 'ask-url', 'method' => 'elicitation/create', 'params' => [
                    'mode' => 'url', 'message' => 'Confirm in the browser', 'url' => 'https://example.test/authorize', 'elicitationId' => 'session-ask',
                ]]));
                return new Response(202);
            },
            static function (RequestInterface $request) use ($events): Response {
                self::assertSame('/messages', $request->getUri()->getPath());
                self::assertSame(['jsonrpc' => '2.0', 'id' => 'ask-url', 'result' => ['action' => 'decline']], Json::decodeObject((string) $request->getBody()));
                $events->pushAsync(self::textResult(2, 'declined'));
                return new Response(202);
            },
        ]);
        $handler = $this->createMock(McpElicitationHandler::class);
        $handler->expects(self::once())->method('handle')->willReturnCallback(static function (McpElicitationRequest $request): McpElicitationResult {
            self::assertSame('url', $request->mode());
            self::assertSame('session-ask', $request->elicitationId);
            self::assertSame('https://example.test/authorize', $request->url);

            return McpElicitationResult::decline();
        });
        $mcp = new TransportMcpClient(new SseMcpTransport('https://mcp.example.test/sse', $http, timeoutSeconds: 2), self::config($handler));
        try {
            self::assertSame('declined', $mcp->callTool('connect', [])->content[0]->toArray()['text']);
        } finally {
            $mcp->close();
            $events->complete();
        }
    }

    public function testModernStreamUsesOnlyItsMatchedResultAndDoesNotDispatchServerRequests(): void
    {
        $http = self::client([
            self::resultResponse(1, ['supportedVersions' => ['2026-07-28']]),
            new Response(200, ['Content-Type' => 'text/event-stream'], self::question(2) . self::textResult(2, 'modern result')),
        ]);
        $handler = $this->createMock(McpElicitationHandler::class);
        $handler->expects(self::never())->method('handle');
        $mcp = new TransportMcpClient(new HttpMcpTransport('https://mcp.example.test', $http), new McpClientConfig(elicitationHandler: $handler));
        try {
            self::assertSame('modern result', $mcp->callTool('get_name', [])->content[0]->toArray()['text']);
        } finally {
            $mcp->close();
        }
    }

    private static function config(McpElicitationHandler $handler): McpClientConfig
    {
        return new McpClientConfig(requestTimeoutSeconds: 2, elicitationHandler: $handler, useServerDiscovery: false);
    }

    /** @param list<Response|callable(RequestInterface): Response> $responses */
    private static function client(array $responses): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    }

    /** @param Queue<string> $events */
    private static function stream(Queue $events): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], new CooperativeResponseBody(new ReadableIterableStream($events->iterate())));
    }

    /** @param array<string, mixed> $packet */
    private static function event(array $packet): string
    {
        return 'data: ' . Json::encode(['jsonrpc' => '2.0'] + $packet) . "\n\n";
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    private static function resultResponse(int $id, array $payload, array $headers = []): Response
    {
        return new Response(200, $headers, Json::encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $payload]));
    }

    private static function question(int $id): string
    {
        return self::event(['id' => $id, 'method' => 'elicitation/create', 'params' => [
            'mode' => 'form', 'message' => 'Who are you?', 'requestedSchema' => ['type' => 'object'],
        ]]);
    }

    private static function textResult(int $id, string $text): string
    {
        return self::event(['id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $text]]]]);
    }
}
