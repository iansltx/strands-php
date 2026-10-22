<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Hooks\HookRegistry;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpClientEvent;
use Strands\Mcp\McpElicitationHandler;
use Strands\Mcp\McpElicitationRequest;
use Strands\Mcp\McpElicitationResult;
use Strands\Mcp\McpProtocolException;
use Strands\Mcp\McpTaskExecutionConfig;
use Strands\Mcp\McpToolFilter;
use Strands\Mcp\McpTransport;
use Strands\Mcp\SseMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Messages\TextBlock;
use Strands\Tests\Fixtures\RecordingMcpTransport;

final class McpLifecycleParityTest extends TestCase
{
    public function testInitializeDispatchesNotificationAndCloseCleansUp(): void
    {
        $events = [];
        $hooks = new HookRegistry();
        $hooks->add(
            McpClientEvent::class,
            static function (object $event) use (&$events): void {
                self::assertInstanceOf(McpClientEvent::class, $event);
                $events[] = $event->type;
            },
        );
        $transport = new RecordingMcpTransport([
            'initialize' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => ['tools' => ['listChanged' => true]],
                'serverInfo' => ['name' => 'fake-mcp', 'version' => '1.0.0'],
                'instructions' => 'Prefer the docs search tool.',
            ],
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(serverName: 'docs', hooks: $hooks, useServerDiscovery: false),
        );

        $result = $client->initialize();

        self::assertTrue($client->isInitialized());
        self::assertSame('Prefer the docs search tool.', $client->serverInstructions());
        self::assertSame('fake-mcp', $result->serverInfo['name']);
        self::assertSame('initialize', $transport->requests[0]['method']);
        self::assertSame('2025-11-25', $transport->requests[0]['params']['protocolVersion']);
        self::assertSame('notifications/initialized', $transport->notifications[0]['method']);
        self::assertContains('mcp.request.started', $events);
        self::assertContains('mcp.request.completed', $events);
        self::assertContains('mcp.client.initialized', $events);

        $client->close();
        $client->close();

        self::assertFalse($client->isInitialized());
        self::assertSame(1, $transport->closeCalls);
        self::assertContains('mcp.client.closed', $events);
    }

    public function testListToolsPaginatesAndAppliesFilters(): void
    {
        $transport = new RecordingMcpTransport([
            'tools/list' => [
                [
                    'tools' => [
                        ['name' => 'search', 'description' => 'Search docs.'],
                        ['name' => 'internal', 'description' => 'Internal only.'],
                    ],
                    'nextCursor' => 'page-2',
                ],
                [
                    'tools' => [
                        ['name' => 'summarize', 'description' => 'Summarize docs.'],
                    ],
                ],
            ],
        ]);
        $client = new TransportMcpClient($transport);

        $tools = $client->listTools(new McpToolFilter(
            allowed: ['s*'],
            rejected: ['summarize'],
        ));

        self::assertCount(1, $tools);
        self::assertSame('search', $tools[0]->name);
        self::assertSame('tools/list', $transport->requests[0]['method']);
        self::assertSame([], $transport->requests[0]['params']);
        self::assertSame(['cursor' => 'page-2'], $transport->requests[1]['params']);
    }

    public function testPromptsAndResourcesApisRoundTrip(): void
    {
        $transport = new RecordingMcpTransport([
            'prompts/list' => [
                'prompts' => [
                    [
                        'name' => 'review',
                        'description' => 'Review code.',
                        'arguments' => [['name' => 'path', 'required' => true]],
                    ],
                ],
                'nextCursor' => 'more-prompts',
            ],
            'prompts/get' => [
                'description' => 'Review code.',
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => ['type' => 'text', 'text' => 'Review src/Foo.php'],
                    ],
                ],
            ],
            'resources/list' => [
                'resources' => [
                    [
                        'uri' => 'file:///docs/readme.md',
                        'name' => 'readme.md',
                        'mimeType' => 'text/markdown',
                    ],
                ],
            ],
            'resources/read' => [
                'contents' => [
                    [
                        'uri' => 'file:///docs/readme.md',
                        'mimeType' => 'text/markdown',
                        'text' => '# Readme',
                    ],
                ],
            ],
            'resources/templates/list' => [
                'resourceTemplates' => [
                    [
                        'uriTemplate' => 'file:///docs/{name}',
                        'name' => 'doc-template',
                        'mimeType' => 'text/markdown',
                    ],
                ],
            ],
        ]);
        $client = new TransportMcpClient($transport);

        $prompts = $client->listPrompts('first-page');
        $prompt = $client->getPrompt('review', ['path' => 'src/Foo.php']);
        $resources = $client->listResources();
        $resource = $client->readResource('file:///docs/readme.md');
        $templates = $client->listResourceTemplates();

        self::assertSame('more-prompts', $prompts->paginationToken());
        self::assertSame('review', $prompts[0]->name);
        self::assertSame('user', $prompt->messages[0]['role']);
        self::assertSame('file:///docs/readme.md', $resources[0]->uri);
        self::assertSame('# Readme', $resource->contents[0]->text);
        self::assertSame('file:///docs/{name}', $templates[0]->uriTemplate);
        self::assertSame(['name' => 'review', 'arguments' => ['path' => 'src/Foo.php']], $transport->requests[1]['params']);
    }

    public function testElicitationHandlerTurnsProtocolErrorIntoStructuredToolResult(): void
    {
        $transport = new class implements McpTransport {
            /** @var list<array{method: string, params: array<string, mixed>}> */
            public array $requests = [];

            /**
             * @param array<string, mixed> $params
             * @return array<string, mixed>
             */
            public function request(string $method, array $params = []): array
            {
                $this->requests[] = ['method' => $method, 'params' => $params];

                throw new McpProtocolException(-32042, 'elicitation required', [
                    'elicitations' => [
                        [
                            'elicitationId' => 'elicit-1',
                            'message' => 'Authorize access.',
                            'url' => 'https://example.test/auth',
                        ],
                    ],
                ]);
            }
        };
        $handler = new class implements McpElicitationHandler {
            /** @var list<McpElicitationRequest> */
            public array $requests = [];

            public function handle(McpElicitationRequest $request): McpElicitationResult
            {
                $this->requests[] = $request;

                return McpElicitationResult::accept(['code' => 'ok']);
            }
        };
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(elicitationHandler: $handler),
        );

        $result = $client->callTool('secure_lookup', []);

        self::assertTrue($result->isError);
        self::assertCount(1, $handler->requests);
        self::assertSame('elicit-1', $handler->requests[0]->elicitationId);
        self::assertSame('accept', $result->structuredContent['elicitations'][0]['response']['action']);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
    }

    public function testExperimentalTaskExecutionUsesTaskHooksWhenAdvertised(): void
    {
        $events = [];
        $hooks = new HookRegistry();
        $hooks->add(
            McpClientEvent::class,
            static function (object $event) use (&$events): void {
                self::assertInstanceOf(McpClientEvent::class, $event);
                $events[] = $event->type;
            },
        );
        $transport = new RecordingMcpTransport([
            'initialize' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [
                    'tasks' => ['requests' => ['tools' => ['call' => true]]],
                ],
                'serverInfo' => ['name' => 'tasks', 'version' => '1.0.0'],
            ],
            'tools/list' => [
                'tools' => [
                    [
                        'name' => 'slow',
                        'description' => 'Runs slowly.',
                        'inputSchema' => ['type' => 'object'],
                        'execution' => ['taskSupport' => 'optional'],
                    ],
                ],
            ],
            'tools/call_as_task' => ['task' => ['taskId' => 'task-1']],
            'tasks/get' => ['task' => ['taskId' => 'task-1', 'status' => 'completed']],
            'tasks/get_result' => [
                'result' => [
                    'content' => [['type' => 'text', 'text' => 'done']],
                    'isError' => false,
                ],
            ],
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(
                hooks: $hooks,
                taskExecution: new McpTaskExecutionConfig(pollIntervalMilliseconds: 1),
                useServerDiscovery: false,
            ),
        );

        $client->initialize();
        $client->listTools();
        $result = $client->callTool('slow', []);

        self::assertFalse($result->isError);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertSame('done', $result->content[0]->text);
        self::assertSame(
            ['initialize', 'tools/list', 'tools/call_as_task', 'tasks/get', 'tasks/get_result'],
            array_column($transport->requests, 'method'),
        );
        self::assertContains('mcp.task.created', $events);
        self::assertContains('mcp.task.status', $events);
        self::assertContains('mcp.task.completed', $events);
    }

    public function testHttpAndSseTransportsDecodeJsonRpcResponses(): void
    {
        $mock = new MockHandler([
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                '{"jsonrpc":"2.0","id":1,"result":{"ok":true}}',
            ),
            new Response(
                200,
                ['Content-Type' => 'text/event-stream'],
                "data: {\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"mode\":\"sse\"}}\n\n",
            ),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);

        $http = new HttpMcpTransport('https://mcp.example/rpc', $client);
        $sse = new SseMcpTransport('https://mcp.example/rpc', $client);

        self::assertSame(['ok' => true], $http->request('ping'));
        self::assertSame(['mode' => 'sse'], $sse->request('ping'));
    }
}
