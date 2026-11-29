<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpCancellationToken;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpElicitationHandler;
use Strands\Mcp\McpElicitationRequest;
use Strands\Mcp\McpElicitationResult;
use Strands\Mcp\McpInputRequiredRoundsExceededException;
use Strands\Mcp\McpOAuthCredentials;
use Strands\Mcp\McpProgress;
use Strands\Mcp\McpProgressHandler;
use Strands\Mcp\McpTaskExecutionConfig;
use Strands\Mcp\McpTool;
use Strands\Mcp\McpToolsChangedHandler;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Support\Json;
use Strands\Tests\Fixtures\NotifyingMcpTransport;
use Strands\Tests\Fixtures\RecordingMcpTransport;

/**
 * Parity coverage for the in-window upstream MCP audit
 * (python/v1.41.0 -> python/v1.57.2).
 *
 * Every case runs against a fake transport or a Guzzle mock handler: no live
 * MCP server, no network, no sleeps.
 */
final class UpstreamMcpParityTest extends TestCase
{
    // ---------------------------------------------------------------- OAuth --

    /**
     * `48123d7c`: OAuth client_credentials authenticates streamable HTTP
     * requests, discovering the token endpoint from server metadata.
     */
    public function testOAuthClientCredentialsAuthorizeRequests(): void
    {
        /** @var list<RequestInterface> $history */
        $history = [];
        $client = $this->mockClient([
            new Response(200, ['Content-Type' => 'application/json'], Json::encode([
                'authorization_servers' => ['https://auth.example.com'],
                'scopes_supported' => ['mcp:read', 'mcp:write'],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], Json::encode([
                'token_endpoint' => 'https://auth.example.com/token',
            ])),
            new Response(200, ['Content-Type' => 'application/json'], Json::encode([
                'access_token' => 'token-abc',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ])),
            self::modernDiscoveryResponse(),
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                Json::encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => $this->toolResultResponse()]),
            ),
        ], $history);

        $transport = new HttpMcpTransport(
            'https://mcp.example.com/mcp',
            $client,
            credentials: new McpOAuthCredentials('client-id', 'client-secret'),
        );

        (new TransportMcpClient($transport))->callTool('search', ['q' => 'php']);

        self::assertCount(5, $history);
        $tokenRequest = $history[2];
        self::assertSame(
            'Basic ' . base64_encode('client-id:client-secret'),
            $tokenRequest->getHeaderLine('Authorization'),
        );
        self::assertStringContainsString('grant_type=client_credentials', (string) $tokenRequest->getBody());
        // The server's advertised scopes win over the configured ones.
        self::assertStringContainsString('scope=mcp%3Aread+mcp%3Awrite', (string) $tokenRequest->getBody());

        $mcpRequest = $history[4];
        self::assertSame('Bearer token-abc', $mcpRequest->getHeaderLine('Authorization'));
        self::assertSame('https://mcp.example.com/mcp', (string) $mcpRequest->getUri());
    }

    /**
     * `48123d7c`: the token is reused across calls until it expires.
     */
    public function testOAuthTokenIsReusedAcrossRequests(): void
    {
        /** @var list<RequestInterface> $history */
        $history = [];
        $http = $this->mockClient([
            new Response(200, [], Json::encode(['resource' => 'https://mcp.example.com'])),
            new Response(200, [], Json::encode([
                'token_endpoint' => 'https://auth.example.com/token',
            ])),
            new Response(200, [], Json::encode(['access_token' => 'token-abc'])),
            self::modernDiscoveryResponse(),
            new Response(
                200,
                [],
                Json::encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => $this->toolResultResponse()]),
            ),
            new Response(
                200,
                [],
                Json::encode(['jsonrpc' => '2.0', 'id' => 3, 'result' => $this->toolResultResponse()]),
            ),
        ], $history);

        $transport = new HttpMcpTransport(
            'https://mcp.example.com/mcp',
            $http,
            credentials: new McpOAuthCredentials('client-id', 'client-secret'),
        );
        $client = new TransportMcpClient($transport);

        $client->callTool('search', []);
        $client->callTool('search', []);

        self::assertSame(6, count($history));
        self::assertSame('Bearer token-abc', $history[5]->getHeaderLine('Authorization'));
    }

    /**
     * `48123d7c`: error messages name only the offending keys, never values.
     */
    public function testOAuthCredentialsValidationNamesKeysNotValues(): void
    {
        try {
            McpOAuthCredentials::fromArray(['client_secret' => 'super-secret']);
            self::fail('Expected missing-key validation to fail.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "'auth' is missing required keys: client_id",
                $exception->getMessage(),
            );
            self::assertStringNotContainsString('super-secret', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "server 'docs': 'auth' requires 'scopes' to be a list of strings",
        );
        McpOAuthCredentials::fromArray(
            ['client_id' => 'a', 'client_secret' => 'b', 'scopes' => 'not-a-list'],
            'docs',
        );
    }

    /**
     * `48123d7c`: an `auth` entry is accepted in a server config and reaches the
     * HTTP transport.
     */
    public function testConfigAuthBuildsOAuthTransport(): void
    {
        $resolved = \Strands\Mcp\McpConfigLoader::resolve([
            'docs' => [
                'url' => 'https://mcp.example.com/mcp',
                'auth' => [
                    'client_id' => 'id-from-config',
                    'client_secret' => 'secret-from-config',
                    'scopes' => ['mcp:read'],
                ],
            ],
        ]);

        self::assertArrayHasKey('docs', $resolved);
        self::assertInstanceOf(HttpMcpTransport::class, $resolved['docs']->transport);
    }

    public function testConfigAuthRejectsNonObject(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "server 'docs': 'auth' must be an object with 'client_id' and 'client_secret'",
        );

        \Strands\Mcp\McpConfigLoader::resolve([
            'docs' => [
                'url' => 'https://mcp.example.com/mcp',
                'auth' => 'nope',
            ],
        ]);
    }

    // ------------------------------------------------------- Cancellation --

    /**
     * `67693b72`: a pre-set cancellation signal cancels before the MCP request
     * starts.
     */
    public function testPreCancelledTokenSkipsTheRequest(): void
    {
        $transport = new RecordingMcpTransport([
            'tools/call' => $this->toolResultResponse(),
        ]);
        $client = new TransportMcpClient($transport);
        $token = new McpCancellationToken();
        $token->cancel();

        $result = $client->callTool('search', [], null, $token);

        self::assertTrue($result->isError);
        self::assertSame(
            'Tool execution cancelled locally; remote execution may have continued',
            $this->firstText($result),
        );
        self::assertSame([], $transport->requests);
    }

    /**
     * `67693b72`: cancellation observed mid-call wins over the arriving result
     * and notifies the server.
     */
    public function testCancellationDuringCallWinsOverResult(): void
    {
        $token = new McpCancellationToken();
        $transport = new NotifyingMcpTransport([
            'tools/call' => $this->toolResultResponse(),
        ]);
        // The server-side hook trips the token while the request is in flight,
        // so the result arrives concurrently with the cancellation.
        $transport->withOnRequest(
            static function (string $method) use ($token): void {
                if ($method === 'tools/call') {
                    $token->cancel();
                }
            },
        );
        $client = new TransportMcpClient($transport);

        $result = $client->callTool('search', [], null, $token);

        self::assertTrue($result->isError);
        self::assertSame(
            'Tool execution cancelled locally; remote execution may have continued',
            $this->firstText($result),
        );
        self::assertTrue($result->metadata['cancelled'] ?? false);
        self::assertSame('notifications/cancelled', $transport->notifications[0]['method']);
        self::assertSame(
            'Strands agent invocation cancelled',
            $transport->notifications[0]['params']['reason'],
        );
    }

    /**
     * `67693b72`: a cleared token lets the call through and the shared session
     * stays reusable.
     */
    public function testResetTokenReusesTheSession(): void
    {
        $transport = new RecordingMcpTransport([
            'tools/call' => $this->toolResultResponse(),
        ]);
        $client = new TransportMcpClient($transport);
        $token = new McpCancellationToken();
        $token->cancel();

        $cancelled = $client->callTool('search', [], null, $token);
        $token->reset();
        $succeeded = $client->callTool('search', [], null, $token);

        self::assertTrue($cancelled->isError);
        self::assertFalse($succeeded->isError);
        self::assertCount(1, $transport->requests);
    }

    // ------------------------------------------------------------ Progress --

    /**
     * `65f7a384`: progress notifications reach the per-call handler and the
     * call carries a progress token.
     */
    public function testProgressNotificationsReachTheHandler(): void
    {
        $seen = [];
        $handler = new class ($seen) implements McpProgressHandler {
            /** @param list<McpProgress> $seen */
            public function __construct(private array &$seen)
            {
            }

            public function handle(McpProgress $progress): void
            {
                $this->seen[] = $progress;
            }

            /** @return list<McpProgress> */
            public function seen(): array
            {
                return $this->seen;
            }
        };

        $transport = new NotifyingMcpTransport([
            'tools/call' => [
                $this->toolResultResponse(),
                $this->toolResultResponse(),
            ],
        ]);
        // Notifications are framed with the token the client issued for the call,
        // which only the recorded request params reveal.
        $transport->withOnRequest(
            static function (string $method, array $params) use ($transport): void {
                if ($method !== 'tools/call') {
                    return;
                }

                $token = (string) ($params['_meta']['progressToken'] ?? '');
                $transport->queueNotification('notifications/progress', [
                    'progressToken' => 'some-other-token',
                    'progress' => 1,
                ]);
                $transport->queueNotification('notifications/progress', [
                    'progressToken' => $token,
                    'progress' => 2,
                    'total' => 10,
                    'message' => 'halfway',
                ]);
            },
        );

        $client = new TransportMcpClient($transport);
        $result = $client->callTool('search', [], null, null, $handler);

        self::assertFalse($result->isError);
        // Only the notification matching the call's own progress token is delivered.
        self::assertCount(1, $handler->seen());
        self::assertSame(2.0, $handler->seen()[0]->progress);
        self::assertSame(10.0, $handler->seen()[0]->total);
        self::assertSame('halfway', $handler->seen()[0]->message);
        self::assertArrayHasKey('progressToken', $transport->requests[0]['params']['_meta']);
    }

    /**
     * `65f7a384`: the instance-level handler applies when a call supplies none.
     */
    public function testConfigProgressHandlerIsTheDefault(): void
    {
        $seen = [];
        $handler = new class ($seen) implements McpProgressHandler {
            /** @param list<McpProgress> $seen */
            public function __construct(private array &$seen)
            {
            }

            public function handle(McpProgress $progress): void
            {
                $this->seen[] = $progress;
            }

            /** @return list<McpProgress> */
            public function seen(): array
            {
                return $this->seen;
            }
        };

        $transport = new NotifyingMcpTransport([
            'tools/call' => $this->toolResultResponse(),
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(progressHandler: $handler),
        );

        $client->callTool('search', []);

        // The instance-level handler still issues a progress token for the call.
        self::assertArrayHasKey('progressToken', $transport->requests[0]['params']['_meta']);
        // No notification was framed, so the handler observed nothing.
        self::assertSame([], $handler->seen());
    }

    // --------------------------------------------------- Input-required --

    /**
     * `47b9dadd` / `582bb480`: a tool call resolves embedded input requests and
     * retries carrying the responses and the echoed request state.
     */
    public function testToolCallResolvesInputRequiredAndRetries(): void
    {
        $handler = new class implements McpElicitationHandler {
            /** @var list<McpElicitationRequest> */
            public array $requests = [];

            public function handle(McpElicitationRequest $request): McpElicitationResult
            {
                $this->requests[] = $request;

                return McpElicitationResult::accept(['value' => 'x']);
            }
        };

        $transport = new RecordingMcpTransport([
            'tools/call' => [
                [
                    'inputRequests' => [
                        'q1' => [
                            'elicitationId' => 'ask-name',
                            'message' => 'Your name?',
                        ],
                    ],
                    'requestState' => 'state-1',
                ],
                $this->toolResultResponse(),
            ],
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(elicitationHandler: $handler),
        );

        $result = $client->callTool('ask', []);

        self::assertFalse($result->isError);
        self::assertCount(1, $handler->requests);
        self::assertSame('ask-name', $handler->requests[0]->elicitationId);

        self::assertCount(2, $transport->requests);
        $retry = $transport->requests[1]['params'];
        self::assertSame('accept', $retry['inputResponses']['q1']['action']);
        self::assertSame('state-1', $retry['requestState']);
    }

    /**
     * `582bb480`: prompts and resources drive the same input-required loop.
     */
    public function testPromptAndResourceDriveInputRequired(): void
    {
        $handler = new class implements McpElicitationHandler {
            public function handle(McpElicitationRequest $request): McpElicitationResult
            {
                return McpElicitationResult::accept(['value' => 'ok']);
            }
        };

        $transport = new RecordingMcpTransport([
            'prompts/get' => [
                [
                    'inputRequests' => ['p1' => ['message' => 'Topic?']],
                    'requestState' => 'prompt-state',
                ],
                [
                    'messages' => [
                        [
                            'role' => 'user',
                            'content' => ['type' => 'text', 'text' => 'hello'],
                        ],
                    ],
                ],
            ],
            'resources/read' => [
                [
                    'inputRequests' => ['r1' => ['message' => 'Confirm?']],
                    'requestState' => 'resource-state',
                ],
                [
                    'contents' => [
                        [
                            'uri' => 'file:///a.txt',
                            'mimeType' => 'text/plain',
                            'text' => 'body',
                        ],
                    ],
                ],
            ],
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(elicitationHandler: $handler),
        );

        $prompt = $client->getPrompt('greet', ['topic' => 'php']);
        self::assertCount(1, $prompt->messages);
        self::assertSame('prompt-state', $transport->requests[1]['params']['requestState']);

        $resource = $client->readResource('file:///a.txt');
        self::assertCount(1, $resource->contents);
        self::assertSame('resource-state', $transport->requests[3]['params']['requestState']);
    }

    /**
     * `47b9dadd`: a server that never stops asking raises the round-cap error.
     */
    public function testInputRequiredRoundCapIsEnforced(): void
    {
        $handler = new class implements McpElicitationHandler {
            public function handle(McpElicitationRequest $request): McpElicitationResult
            {
                return McpElicitationResult::accept(['value' => 'x']);
            }
        };

        $transport = new RecordingMcpTransport([
            'tools/call' => [
                'inputRequests' => ['q1' => ['message' => 'again?']],
                'requestState' => 'looping',
            ],
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(elicitationHandler: $handler, inputRequiredMaxRounds: 3),
        );

        try {
            $client->callTool('ask', []);
            self::fail('Expected the round cap to trip.');
        } catch (McpInputRequiredRoundsExceededException $exception) {
            self::assertSame(3, $exception->maxRounds);
            self::assertSame(
                'MCP server returned an input-required result for 3 rounds.',
                $exception->getMessage(),
            );
        }

        // One initial call plus three retries.
        self::assertCount(4, $transport->requests);
    }

    /**
     * `47b9dadd`: a state-only result polls without carrying responses.
     */
    public function testStateOnlyInputRequiredPollsWithoutResponses(): void
    {
        $transport = new RecordingMcpTransport([
            'tools/call' => [
                ['requestState' => 'poll-1'],
                $this->toolResultResponse(),
            ],
        ]);
        $client = new TransportMcpClient($transport);

        $result = $client->callTool('poll', []);

        self::assertFalse($result->isError);
        self::assertCount(2, $transport->requests);
        self::assertSame('poll-1', $transport->requests[1]['params']['requestState']);
        self::assertArrayNotHasKey('inputResponses', $transport->requests[1]['params']);
    }

    /**
     * `47b9dadd`: without a handler an embedded input request cannot be answered.
     */
    public function testInputRequiredWithoutHandlerFails(): void
    {
        $transport = new RecordingMcpTransport([
            'tools/call' => [
                ['inputRequests' => ['q1' => ['message' => 'Who?']]],
                $this->toolResultResponse(),
            ],
        ]);
        $client = new TransportMcpClient($transport);

        $this->expectException(\Strands\Mcp\McpProtocolException::class);
        $this->expectExceptionMessage(
            'MCP server requested additional input but no elicitation handler is configured.',
        );

        $client->callTool('ask', []);
    }

    // ----------------------------------------------------- Server discovery --

    /**
     * `00dd3c56`: `server/discover` negotiates without the legacy handshake.
     */
    public function testServerDiscoveryReplacesInitializeHandshake(): void
    {
        $transport = new RecordingMcpTransport([
            'server/discover' => [
                'protocolVersions' => ['2026-07-28'],
                'capabilities' => ['tools' => ['listChanged' => true]],
                'serverInfo' => ['name' => 'discovered', 'version' => '2.0.0'],
                'instructions' => 'Use the fast tool.',
            ],
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(useServerDiscovery: true),
        );

        $result = $client->initialize();

        self::assertSame('discovered', $result->serverInfo['name']);
        self::assertSame('Use the fast tool.', $client->serverInstructions());
        self::assertSame('server/discover', $transport->requests[0]['method']);
        self::assertSame([], $transport->notifications);
    }

    /**
     * `00dd3c56`: a pre-2026 server that rejects discovery falls back to the
     * legacy `initialize` handshake.
     */
    public function testServerDiscoveryFallsBackToInitialize(): void
    {
        $transport = new class implements \Strands\Mcp\McpTransport {
            /** @var list<string> */
            public array $methods = [];

            /** @param array<string, mixed> $params */
            public function request(string $method, array $params = []): array
            {
                $this->methods[] = $method;

                if ($method === 'server/discover') {
                    throw new \Strands\Mcp\McpProtocolException(-32601, 'Method not found');
                }

                return [
                    'protocolVersion' => '2025-11-25',
                    'capabilities' => [],
                    'serverInfo' => ['name' => 'legacy', 'version' => '1.0.0'],
                ];
            }
        };

        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(useServerDiscovery: true),
        );

        $result = $client->initialize();

        self::assertSame('legacy', $result->serverInfo['name']);
        self::assertSame(['server/discover', 'initialize'], $transport->methods);
    }

    /**
     * `00dd3c56`: with discovery off the legacy handshake is the only call.
     */
    public function testInitializeUsesLegacyHandshakeWithExplicitOptOut(): void
    {
        $transport = new RecordingMcpTransport([
            'initialize' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [],
                'serverInfo' => ['name' => 'legacy', 'version' => '1.0.0'],
            ],
        ]);
        $client = new TransportMcpClient($transport, new McpClientConfig(useServerDiscovery: false));

        $client->initialize();

        self::assertSame('initialize', $transport->requests[0]['method']);
    }

    // -------------------------------------------------- List-change refresh --

    /**
     * `27a30e05`: a list-changed notification refreshes the cached tools and
     * invokes the handler with the previous and refreshed names.
     */
    public function testToolsListChangedRefreshesTheCache(): void
    {
        $transport = new NotifyingMcpTransport([
            'tools/list' => [
                [
                    'tools' => [
                        ['name' => 'search', 'inputSchema' => ['type' => 'object']],
                        ['name' => 'fetch', 'inputSchema' => ['type' => 'object']],
                    ],
                ],
                [
                    'tools' => [
                        ['name' => 'search', 'inputSchema' => ['type' => 'object']],
                        ['name' => 'summarize', 'inputSchema' => ['type' => 'object']],
                    ],
                ],
            ],
        ]);
        $handler = new class implements McpToolsChangedHandler {
            /** @var list<string> */
            public array $previous = [];

            /** @var list<string> */
            public array $refreshed = [];

            /**
             * @param list<string> $previousNames
             * @param list<McpTool> $refreshedTools
             */
            public function handle(array $previousNames, array $refreshedTools): void
            {
                $this->previous = $previousNames;
                $this->refreshed = array_map(
                    static fn(McpTool $tool): string => $tool->name,
                    $refreshedTools,
                );
            }
        };

        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(onToolsChanged: $handler),
        );

        $initial = $client->listTools();
        self::assertSame(['search', 'fetch'], array_map(
            static fn(McpTool $tool): string => $tool->name,
            $initial,
        ));

        $transport->queueNotification('notifications/tools/list_changed');

        // The next request drains the notification and triggers the refresh.
        $client->refreshTools();

        self::assertSame(['search', 'fetch'], $handler->previous);
        self::assertSame(['search', 'summarize'], $handler->refreshed);
        self::assertSame(['search', 'summarize'], array_map(
            static fn(McpTool $tool): string => $tool->name,
            $client->cachedTools(),
        ));
    }

    /**
     * `27a30e05`: without a handler a list-changed notification is inert.
     */
    public function testListChangedWithoutHandlerDoesNotRefresh(): void
    {
        $transport = new NotifyingMcpTransport([
            'tools/list' => [
                [
                    'tools' => [
                        ['name' => 'search', 'inputSchema' => ['type' => 'object']],
                    ],
                ],
                [
                    'tools' => [
                        ['name' => 'search', 'inputSchema' => ['type' => 'object']],
                        ['name' => 'fetch', 'inputSchema' => ['type' => 'object']],
                    ],
                ],
            ],
        ]);
        $client = new TransportMcpClient($transport);

        $client->listTools();
        $transport->queueNotification('notifications/tools/list_changed');
        $client->refreshTools();

        // Only the explicit refresh re-listed; the notification did not.
        self::assertCount(2, $transport->requests);
    }

    // ----------------------------------------------------- Framing / intake --

    /**
     * SSE framing: a notification event ahead of the response is queued rather
     * than returned, and the matching response is decoded.
     */
    public function testSseFramingQueuesNotificationsAndReturnsTheMatchingResponse(): void
    {
        $body = "event: message\n"
            . 'data: ' . Json::encode([
                'jsonrpc' => '2.0',
                'method' => 'notifications/tools/list_changed',
                'params' => ['listId' => 'l1'],
            ]) . "\n\n"
            . "event: message\n"
            . 'data: ' . Json::encode([
                'jsonrpc' => '2.0',
                'id' => 2,
                'result' => ['content' => [], 'isError' => false],
            ]) . "\n\n";

        $mock = new MockHandler([
            self::modernDiscoveryResponse(),
            new Response(200, ['Content-Type' => 'text/event-stream'], $body),
        ]);
        $transport = new HttpMcpTransport(
            'https://mcp.example.com/mcp',
            new Client(['handler' => HandlerStack::create($mock)]),
        );
        $events = [];
        $hooks = new \Strands\Hooks\HookRegistry();
        $hooks->add(
            \Strands\Mcp\McpClientEvent::class,
            static function (object $event) use (&$events): void {
                if ($event instanceof \Strands\Mcp\McpClientEvent) {
                    $events[] = $event->type;
                }
            },
        );
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(hooks: $hooks),
        );

        $result = $client->callTool('search', []);

        self::assertFalse($result->isError);
        // The client drained the framed notification during the request.
        self::assertContains('mcp.server.notification', $events);
        // Draining is destructive: nothing is left for the transport to replay.
        self::assertSame([], $transport->drainNotifications());
    }

    /**
     * An extension entry on a legacy-initialized session must not select either
     * finalized SEP-2663 traffic or the legacy task route.
     */
    public function testTasksExtensionRequiresModernNegotiation(): void
    {
        $transport = new RecordingMcpTransport([
            'initialize' => [
                'protocolVersion' => '2026-07-28',
                'capabilities' => ['extensions' => ['io.modelcontextprotocol/tasks' => []]],
                'serverInfo' => ['name' => 'tasks', 'version' => '2.0.0'],
            ],
            'tools/list' => [
                'tools' => [
                    [
                        'name' => 'slow',
                        'inputSchema' => ['type' => 'object'],
                        'execution' => ['taskSupport' => 'optional'],
                    ],
                ],
            ],
            'tools/call' => ['content' => [], 'isError' => false],
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(taskExecution: new McpTaskExecutionConfig(), useServerDiscovery: false),
        );

        $client->initialize();
        $client->listTools();
        $result = $client->callTool('slow', []);

        self::assertFalse($result->isError);
        self::assertSame(['initialize', 'tools/list', 'tools/call'], array_column($transport->requests, 'method'));
    }

    /**
     * `67693b72`: a dropped connection surfaces promptly instead of letting the
     * caller spin until the request timeout.
     */
    public function testStdioDisconnectWakesTheCaller(): void
    {
        $transport = new StdioMcpTransport(
            '/bin/sh',
            ['-c', 'exit 0'],
            [],
            null,
            30,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Connection to the MCP server was closed.');

        $transport->request('tools/list');
    }

    /**
     * `67693b72`: a closed client refuses further requests so a caller waiting
     * on the next wake-up sees a failure rather than a silent stall.
     */
    public function testClosedClientRefusesFurtherRequests(): void
    {
        $transport = new RecordingMcpTransport([
            'initialize' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [],
                'serverInfo' => ['name' => 'fake', 'version' => '1.0.0'],
            ],
        ]);
        $client = new TransportMcpClient($transport, new McpClientConfig(useServerDiscovery: false));
        $client->initialize();
        $client->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'MCP client is closed. Call initialize() before issuing requests.',
        );

        $client->listTools();
    }

    /**
     * Build a Guzzle client over scripted responses that records each request.
     *
     * Requests are captured by a local middleware rather than
     * `Middleware::history` so the recorded list keeps a precise element type.
     *
     * @param list<Response> $responses
     * @param list<RequestInterface> $history
     * @param-out list<RequestInterface> $history
     */
    private function mockClient(array $responses, array &$history): Client
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(
            static function (callable $handler) use (&$history): callable {
                return static function (
                    RequestInterface $request,
                    array $options,
                ) use (
                    $handler,
                    &$history
                ) {
                    $history[] = $request;

                    return $handler($request, $options);
                };
            },
        );

        return new Client(['handler' => $stack]);
    }

    /**
     * Read the text of a tool result's first content block.
     *
     * @return string|null
     */
    private function firstText(\Strands\Mcp\McpToolResult $result): ?string
    {
        $block = $result->content[0] ?? null;

        return $block instanceof \Strands\Messages\TextBlock ? $block->text : null;
    }

    private static function modernDiscoveryResponse(): Response
    {
        return new Response(200, [], Json::encode([
            'jsonrpc' => '2.0', 'id' => 1, 'result' => ['supportedVersions' => ['2026-07-28']],
        ]));
    }

    /** @return array<string, mixed> */
    private function toolResultResponse(): array
    {
        return [
            'content' => [['type' => 'text', 'text' => 'done']],
            'isError' => false,
        ];
    }
}
