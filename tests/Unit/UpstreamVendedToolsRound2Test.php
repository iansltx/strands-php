<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\A2A\A2ARemoteConfig;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpResolvedServerConfig;
use Strands\Mcp\McpToolFilter;
use Strands\Mcp\McpTransport;
use Strands\Messages\JsonBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\RecordingMcpTransport;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\VendedTools\A2AClient;
use Strands\VendedTools\McpRouter;
use Strands\VendedTools\McpRouterCommand;
use Strands\VendedTools\McpRouterConfig;

final class UpstreamVendedToolsRound2Test extends TestCase
{
    private const ENDPOINT = 'https://agent.example.com';

    // ---- MCPRouter: construction ---------------------------------------------------

    public function testMcpRouterRejectsAnEmptyAllowlist(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            '`servers` must not be empty; the mcp_router tool requires at least one server',
        );
        new McpRouterConfig([]);
    }

    public function testMcpRouterRejectsANonPositiveConnectionCap(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('`max_connections` must be at least 1');
        new McpRouterConfig(
            servers: ['mcp' => ['url' => 'https://mcp.example.com/mcp']],
            maxConnections: 0,
        );
    }

    public function testMcpRouterRejectsANonStringServerName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('MCP server names must be non-empty strings.');
        /** @phpstan-ignore-next-line intentionally invalid allowlist key */
        new McpRouterConfig(['' => ['url' => 'https://mcp.example.com/mcp']]);
    }

    public function testMcpRouterDefaultsAndDescriptionListThePermittedServers(): void
    {
        $router = McpRouter::make(new McpRouterConfig([
            'my-server' => ['url' => 'https://mcp.example.com/mcp'],
            'another' => ['url' => 'https://other.example.com/mcp'],
        ]));

        self::assertSame('mcp_router', $router->name());
        self::assertSame(
            McpRouter::DESCRIPTION . " Permitted server names: 'another', 'my-server'.",
            $router->description(),
        );
        self::assertStringContainsString(
            "'connect' opens a connection to a permitted server.",
            $router->description(),
        );
        self::assertStringContainsString(
            'Use connection_id to identify which connection to use for list_tools, call_tool, '
            . 'and disconnect.',
            $router->description(),
        );

        $schema = $router->spec()->inputSchema;
        self::assertSame(
            ['connect', 'list_connections', 'list_tools', 'call_tool', 'disconnect'],
            $schema['properties']['command']['enum'],
        );
        self::assertSame(['command'], $schema['required']);
        self::assertSame(
            ['connect', 'list_connections', 'list_tools', 'call_tool', 'disconnect'],
            array_map(
                static fn(McpRouterCommand $command): string => $command->value,
                McpRouterCommand::cases(),
            ),
        );
    }

    public function testMcpRouterHonoursACustomNameAndDescription(): void
    {
        $router = McpRouter::make(new McpRouterConfig(
            servers: ['mcp' => ['url' => 'https://mcp.example.com/mcp']],
            name: 'server_router',
            description: 'Custom description.',
        ));

        self::assertSame('server_router', $router->name());
        self::assertSame('Custom description.', $router->description());
    }

    public function testMcpRouterResolvesRawServerConfigsThroughTheConfigLoader(): void
    {
        $config = new McpRouterConfig([
            'docs' => ['url' => 'https://mcp.example.com/mcp', 'toolNamePrefix' => 'docs_'],
        ]);

        $resolved = $config->client('docs');

        self::assertInstanceOf(McpResolvedServerConfig::class, $resolved);
        self::assertSame('docs', $resolved->name);
        self::assertSame('docs_', $resolved->clientConfig->toolNamePrefix);
        self::assertSame('docs', $config->permittedServerNames());
        self::assertNull($config->client('missing'));
    }

    public function testMcpRouterResolvesPrefixedServerConfigsThroughTheToolPrefixFlag(): void
    {
        $config = new McpRouterConfig([
            'my server' => ['command' => 'noop'],
        ]);

        $resolved = $config->client('my server');

        self::assertInstanceOf(McpResolvedServerConfig::class, $resolved);
        self::assertSame('my server', $resolved->name);
    }

    // ---- MCPRouter: command validation ------------------------------------------------

    public function testMcpRouterRejectsAnUnknownCommand(): void
    {
        $result = $this->runRouter($this->router(), ['command' => 'teleport']);

        self::assertSame('error', $result->status);
        self::assertSame('Error: Unknown command: teleport', self::assertText($result, 0)->text);
    }

    public function testMcpRouterRejectsAMissingConnectionId(): void
    {
        $result = $this->runRouter($this->router(), ['command' => 'list_tools']);

        self::assertSame('error', $result->status);
        self::assertSame(
            "Error: `connection_id` is required for all commands except 'list_connections'",
            self::assertText($result, 0)->text,
        );
    }

    public function testMcpRouterRejectsAServerOutsideTheAllowlist(): void
    {
        $result = $this->runRouter(
            $this->router(),
            ['command' => 'connect', 'connection_id' => 'c1', 'server_name' => 'evil'],
        );

        self::assertSame('error', $result->status);
        self::assertSame(
            "Error: Server 'evil' is not on the MCP server allowlist: mcp",
            self::assertText($result, 0)->text,
        );
    }

    public function testMcpRouterRequiresAServerNameToConnect(): void
    {
        $result = $this->runRouter(
            $this->router(),
            ['command' => 'connect', 'connection_id' => 'c1'],
        );

        self::assertSame('error', $result->status);
        self::assertSame(
            "Error: `server_name` is required for command='connect'",
            self::assertText($result, 0)->text,
        );
    }

    public function testMcpRouterReportsNoActiveConnectionForUnknownIds(): void
    {
        $result = $this->runRouter(
            $this->router(),
            ['command' => 'list_tools', 'connection_id' => 'nope'],
        );

        self::assertSame('error', $result->status);
        self::assertSame(
            "Error: No active connection for id 'nope'",
            self::assertText($result, 0)->text,
        );
    }

    public function testMcpRouterReportsAFailedServerInitialisation(): void
    {
        $router = McpRouter::make(new McpRouterConfig([
            'broken' => ['url' => 'https://mcp.example.com/mcp', 'transport' => 'carrier-pigeon'],
        ]));

        $result = $this->runRouter(
            $router,
            ['command' => 'connect', 'connection_id' => 'c1', 'server_name' => 'broken'],
        );

        self::assertSame('error', $result->status);
        self::assertSame(
            "Error: Server 'broken' failed to initialise; check the server config",
            self::assertText($result, 0)->text,
        );
    }

    public function testMcpRouterValidatesInputAgainstItsSchema(): void
    {
        $result = $this->runRouter($this->router(), [
            'command' => 'list_connections',
            'connection_id' => 123,
        ]);

        self::assertSame('error', $result->status);
        self::assertSame(
            'Error: Property "connection_id" must be of type string.',
            self::assertText($result, 0)->text,
        );
    }

    public function testMcpRouterListsNothingBeforeAnyConnectionExists(): void
    {
        $result = $this->runRouter($this->router(), ['command' => 'list_connections']);

        self::assertSame('success', $result->status);
        self::assertSame('', self::assertText($result, 0)->text);
    }

    // ---- MCPRouter: connection lifecycle -----------------------------------------------

    public function testMcpRouterFullLifecycleAcrossTwoServersWithCollidingToolNames(): void
    {
        $alphaTransport = self::mcpTransport([
            'tools/list' => [
                'tools' => [[
                    'name' => 'echo',
                    'description' => 'Echoes input.',
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => ['msg' => ['type' => 'string']],
                    ],
                ]],
            ],
            'tools/call' => ['content' => [['type' => 'text', 'text' => 'hello alpha']], 'isError' => false],
        ]);
        $betaTransport = self::mcpTransport([
            'tools/list' => [
                'tools' => [[
                    'name' => 'echo',
                    'description' => 'Echoes input.',
                    'inputSchema' => ['type' => 'object'],
                ]],
            ],
            'tools/call' => ['content' => [['type' => 'text', 'text' => 'hello beta']], 'isError' => false],
        ]);

        $router = McpRouter::make(new McpRouterConfig([
            'alpha' => self::mcpServer('alpha', $alphaTransport),
            'beta' => self::mcpServer('beta', $betaTransport),
        ]));
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));

        $connectA = $this->runRouter(
            $router,
            ['command' => 'connect', 'connection_id' => 'conn-a', 'server_name' => 'alpha'],
            $agent,
        );
        self::assertSame(
            "Successfully connected to alpha as 'conn-a'",
            self::assertText($connectA, 0)->text,
        );

        $connectB = $this->runRouter(
            $router,
            ['command' => 'connect', 'connection_id' => 'conn-b', 'server_name' => 'beta'],
            $agent,
        );
        self::assertSame(
            "Successfully connected to beta as 'conn-b'",
            self::assertText($connectB, 0)->text,
        );

        $listed = $this->runRouter($router, ['command' => 'list_connections'], $agent);
        self::assertSame('conn-a, conn-b', self::assertText($listed, 0)->text);

        // Colliding tool names stay addressable per connection and route to the right server.
        $callA = $this->runRouter(
            $router,
            [
                'command' => 'call_tool',
                'connection_id' => 'conn-a',
                'tool_name' => 'echo',
                'arguments' => ['msg' => 'hi'],
            ],
            $agent,
        );
        self::assertSame('success', $callA->status);
        self::assertSame('hello alpha', self::assertText($callA, 0)->text);

        $callB = $this->runRouter(
            $router,
            [
                'command' => 'call_tool',
                'connection_id' => 'conn-b',
                'tool_name' => 'echo',
                'arguments' => ['msg' => 'hi'],
            ],
            $agent,
        );
        self::assertSame('success', $callB->status);
        self::assertSame('hello beta', self::assertText($callB, 0)->text);

        self::assertSame(
            ['echo', 'hi'],
            [
                self::toolsCallParams($alphaTransport, 0)['name'],
                self::toolsCallParams($alphaTransport, 0)['arguments']['msg'],
            ],
        );
        self::assertSame('echo', self::toolsCallParams($betaTransport, 0)['name']);

        $disconnect = $this->runRouter(
            $router,
            ['command' => 'disconnect', 'connection_id' => 'conn-a'],
            $agent,
        );
        self::assertSame('Successfully disconnected', self::assertText($disconnect, 0)->text);
        self::assertSame(1, $alphaTransport->closeCalls);
        self::assertSame(0, $betaTransport->closeCalls);

        $afterDisconnect = $this->runRouter(
            $router,
            ['command' => 'list_tools', 'connection_id' => 'conn-a'],
            $agent,
        );
        self::assertSame('error', $afterDisconnect->status);
        self::assertSame(
            "Error: No active connection for id 'conn-a'",
            self::assertText($afterDisconnect, 0)->text,
        );

        $stillOpen = $this->runRouter(
            $router,
            ['command' => 'list_connections'],
            $agent,
        );
        self::assertSame('conn-b', self::assertText($stillOpen, 0)->text);
    }

    public function testMcpRouterListToolsPagesAndKeepsUnprefixedRemoteNames(): void
    {
        $transport = self::mcpTransport([
            'tools/list' => [
                [
                    'tools' => [[
                        'name' => 'first',
                        'description' => '',
                        'inputSchema' => ['type' => 'object'],
                    ]],
                    'nextCursor' => 'page-2',
                ],
                [
                    'tools' => [[
                        'name' => 'second',
                        'description' => 'Second tool.',
                        'inputSchema' => ['type' => 'object'],
                        'annotations' => ['readOnlyHint' => true],
                    ]],
                ],
            ],
            'tools/call' => ['content' => [['type' => 'text', 'text' => 'first called']], 'isError' => false],
        ]);
        $router = McpRouter::make(new McpRouterConfig([
            'docs' => new McpResolvedServerConfig(
                'docs',
                $transport,
                new McpClientConfig(serverName: 'docs', toolNamePrefix: 'docs_', useServerDiscovery: false),
            ),
        ]));
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));
        $this->connect($router, 'docs', 'c1', $agent);

        $listed = $this->runRouter($router, ['command' => 'list_tools', 'connection_id' => 'c1'], $agent);

        self::assertSame('success', $listed->status);
        $json = $listed->content[0] ?? null;
        self::assertInstanceOf(JsonBlock::class, $json);
        $specs = $json->json;
        self::assertIsArray($specs);
        self::assertCount(2, $specs);
        // Unprefixed remote names so call_tool accepts them verbatim, plus the upstream
        // description fallback for a tool that declares none.
        self::assertSame('first', $specs[0]['name']);
        self::assertSame('Tool which performs first', $specs[0]['description']);
        self::assertSame('second', $specs[1]['name']);
        self::assertSame('Second tool.', $specs[1]['description']);
        self::assertSame(['readOnlyHint' => true], $specs[1]['annotations']);
        self::assertSame(['type' => 'object'], $specs[1]['inputSchema']);

        $called = $this->runRouter(
            $router,
            ['command' => 'call_tool', 'connection_id' => 'c1', 'tool_name' => 'first'],
            $agent,
        );
        self::assertSame('success', $called->status);
        self::assertSame('first', self::toolsCallParams($transport, 0)['name']);
        // initialize + two tools/list pages + one tools/call
        self::assertCount(4, $transport->requests);
        self::assertSame('notifications/initialized', $transport->notifications[0]['method']);
    }

    public function testMcpRouterRejectsADuplicateConnectionIdAndStopsTheNewClient(): void
    {
        $transport = self::mcpTransport(['tools/list' => ['tools' => []]]);
        $router = McpRouter::make(new McpRouterConfig(['mcp' => self::mcpServer('mcp', $transport)]));
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));

        $this->connect($router, 'mcp', 'c1', $agent);
        $duplicate = $this->connect($router, 'mcp', 'c1', $agent);

        self::assertSame('error', $duplicate->status);
        self::assertSame(
            "Error: Connection 'c1' already exists. Disconnect it first or use a different connection_id.",
            self::assertText($duplicate, 0)->text,
        );
        // The rejected second client is stopped rather than left dangling.
        self::assertSame(1, $transport->closeCalls);
    }

    public function testMcpRouterEnforcesTheConnectionCap(): void
    {
        $router = McpRouter::make(new McpRouterConfig(
            servers: ['mcp' => self::mcpServer('mcp', self::mcpTransport(['tools/list' => ['tools' => []]]))],
            maxConnections: 2,
        ));
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));

        self::assertSame('success', $this->connect($router, 'mcp', 'c1', $agent)->status);
        self::assertSame('success', $this->connect($router, 'mcp', 'c2', $agent)->status);

        $capped = $this->connect($router, 'mcp', 'c3', $agent);

        self::assertSame('error', $capped->status);
        self::assertSame(
            'Error: Connection limit of 2 reached. '
            . 'Disconnect one of the active connections before opening a new one. '
            . 'Active connection_ids: c1, c2',
            self::assertText($capped, 0)->text,
        );
    }

    public function testMcpRouterIsolatesConnectionsPerAgent(): void
    {
        $router = $this->router();
        $agentA = new Agent(new AgentConfig(model: new ScriptedModel([])));
        $agentB = new Agent(new AgentConfig(model: new ScriptedModel([])));

        $this->connect($router, 'mcp', 'c1', $agentA);

        $isolated = $this->runRouter(
            $router,
            ['command' => 'list_tools', 'connection_id' => 'c1'],
            $agentB,
        );

        self::assertSame('error', $isolated->status);
        self::assertSame(
            "Error: No active connection for id 'c1'",
            self::assertText($isolated, 0)->text,
        );
    }

    public function testMcpRouterLeavesNoConnectionWhenStartFails(): void
    {
        $refusing = new class implements McpTransport {
            public int $closeCalls = 0;

            public function request(string $method, array $params = []): array
            {
                throw new \RuntimeException('connection refused');
            }
        };
        $router = McpRouter::make(new McpRouterConfig([
            'mcp' => new McpResolvedServerConfig('mcp', $refusing, new McpClientConfig(serverName: 'mcp')),
        ]));
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));

        $failed = $this->connect($router, 'mcp', 'c1', $agent);
        self::assertSame('error', $failed->status);
        self::assertSame('Error: connection refused', self::assertText($failed, 0)->text);

        $afterFailure = $this->runRouter(
            $router,
            ['command' => 'list_tools', 'connection_id' => 'c1'],
            $agent,
        );
        self::assertSame('error', $afterFailure->status);
        self::assertSame(
            "Error: No active connection for id 'c1'",
            self::assertText($afterFailure, 0)->text,
        );
    }

    public function testMcpRouterSurfacesPerServerCallFailures(): void
    {
        $transport = self::mcpTransport([
            'tools/list' => ['tools' => [['name' => 'boom']]],
            'tools/call' => [
                'content' => [['type' => 'text', 'text' => 'upstream exploded']],
                'isError' => true,
            ],
        ]);
        $router = McpRouter::make(new McpRouterConfig(['flaky' => self::mcpServer('flaky', $transport)]));
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));
        $this->connect($router, 'flaky', 'c1', $agent);

        $failed = $this->runRouter(
            $router,
            ['command' => 'call_tool', 'connection_id' => 'c1', 'tool_name' => 'boom'],
            $agent,
        );

        self::assertSame('error', $failed->status);
        self::assertSame('Error: Error: upstream exploded', self::assertText($failed, 0)->text);

        $missing = $this->runRouter(
            $router,
            ['command' => 'call_tool', 'connection_id' => 'c1'],
            $agent,
        );
        self::assertSame('error', $missing->status);
        self::assertSame(
            "Error: `tool_name` is required for command='call_tool'",
            self::assertText($missing, 0)->text,
        );
    }

    public function testMcpRouterChecksCallsAgainstTheFilteredListAndRefreshesUnknownNames(): void
    {
        $transport = self::mcpTransport([
            'tools/list' => [
                ['tools' => [['name' => 'public_read'], ['name' => 'private_write']]],
                ['tools' => [['name' => 'public_read'], ['name' => 'public_new'], ['name' => 'private_write']]],
            ],
            'tools/call' => ['content' => [['type' => 'text', 'text' => 'ok']]],
        ]);
        $router = McpRouter::make(new McpRouterConfig([
            'docs' => new McpResolvedServerConfig('docs', $transport, new McpClientConfig(
                toolFilter: McpToolFilter::allow(['public_*']),
                useServerDiscovery: false,
            )),
        ]));
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));
        $this->connect($router, 'docs', 'docs-connection', $agent);
        $common = ['command' => 'call_tool', 'connection_id' => 'docs-connection'];
        $denied = $this->runRouter($router, $common + ['tool_name' => 'private_write'], $agent);
        self::assertSame('error', $denied->status);
        self::assertStringContainsString("Tool 'private_write' is unavailable on connection 'docs-connection'", self::assertText($denied, 0)->text);
        self::assertSame(['initialize', 'tools/list'], array_column($transport->requests, 'method'));

        self::assertSame('ok', self::assertText($this->runRouter($router, $common + ['tool_name' => 'public_read'], $agent), 0)->text);
        self::assertSame('ok', self::assertText($this->runRouter($router, $common + ['tool_name' => 'public_new'], $agent), 0)->text);
        self::assertSame(['initialize', 'tools/list', 'tools/call', 'tools/list', 'tools/call'], array_column($transport->requests, 'method'));
        self::assertSame('public_new', self::toolsCallParams($transport, 1)['name']);
    }

    public function testMcpRouterDrivesARealAgentLoop(): void
    {
        $transport = self::mcpTransport([
            'tools/list' => [
                'tools' => [[
                    'name' => 'echo',
                    'description' => 'Echoes input.',
                    'inputSchema' => ['type' => 'object'],
                ]],
            ],
            'tools/call' => ['content' => [['type' => 'text', 'text' => 'pong']], 'isError' => false],
        ]);
        $router = McpRouter::make(new McpRouterConfig(['mcp' => self::mcpServer('mcp', $transport)]));

        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse(
                    'mcp_router',
                    'router-1',
                    '{"command":"connect","connection_id":"c1","server_name":"mcp"}',
                ),
                Events::toolUse(
                    'mcp_router',
                    'router-2',
                    '{"command":"call_tool","connection_id":"c1","tool_name":"echo","arguments":{}}',
                ),
                Events::text('used the router'),
            ]),
            tools: [$router],
        ));

        $result = $agent->invoke('connect and ping');

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('used the router', $result->text());
        self::assertSame(
            "Successfully connected to mcp as 'c1'",
            self::assertText($this->toolResultAt($agent, 2), 0)->text,
        );
        self::assertSame('pong', self::assertText($this->toolResultAt($agent, 4), 0)->text);
    }

    // ---- A2AClient: factory ----------------------------------------------------------

    public function testA2AClientRejectsAnEmptyAllowlist(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('allowed_endpoints must contain at least one endpoint');
        A2AClient::make();
    }

    public function testA2AClientRejectsNonStringEndpoints(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Each allowed endpoint must be a string URL');
        /** @phpstan-ignore-next-line intentionally invalid allowlist entry */
        A2AClient::make(allowedEndpoints: [123]);
    }

    public function testA2AClientDefaultsAndSchema(): void
    {
        $tool = A2AClient::make(
            allowedEndpoints: ['https://b.example.com', 'https://a.example.com'],
        );

        self::assertSame('a2a_client', $tool->name());
        self::assertSame(
            A2AClient::DESCRIPTION
            . ' Permitted endpoints: https://a.example.com, https://b.example.com.',
            $tool->description(),
        );

        $schema = $tool->spec()->inputSchema;
        self::assertSame(['discover', 'send_message'], $schema['properties']['operation']['enum']);
        self::assertSame(['operation', 'endpoint'], $schema['required']);
        self::assertArrayHasKey('message', $schema['properties']);
    }

    public function testA2AClientHonoursCustomNameAndDescription(): void
    {
        $tool = A2AClient::make(
            name: 'my_agent',
            description: 'My custom description',
            allowedEndpoints: ['https://a.example.com'],
        );

        self::assertSame('my_agent', $tool->name());
        self::assertSame('My custom description', $tool->description());
    }

    // ---- A2AClient: dispatch ---------------------------------------------------------

    public function testA2AClientRejectsAnEndpointOutsideTheAllowlist(): void
    {
        $tool = A2AClient::make(
            allowedEndpoints: ['https://a.example.com', 'https://b.example.com'],
        );

        $result = $this->invokeTool($tool, [
            'operation' => 'discover',
            'endpoint' => 'https://evil.example.com',
        ]);

        self::assertSame('error', $result->status);
        $text = self::assertText($result, 0)->text;
        self::assertSame(
            "Error: Endpoint 'https://evil.example.com' is not in the allowed endpoints list. "
            . "Permitted endpoints: ['https://a.example.com', 'https://b.example.com']",
            $text,
        );
    }

    public function testA2AClientDiscoverReturnsTheAgentCard(): void
    {
        $history = [];
        $tool = $this->a2aTool(
            [new Response(200, [], Json::encode($this->agentCard()))],
            $history,
            headers: ['X-Trace' => '1'],
        );

        $result = $this->invokeTool($tool, [
            'operation' => 'discover',
            'endpoint' => self::ENDPOINT,
        ]);

        self::assertSame('success', $result->status);
        $json = $result->content[0] ?? null;
        self::assertInstanceOf(JsonBlock::class, $json);
        self::assertIsArray($json->json);
        self::assertSame('Test Agent', $json->json['name']);
        self::assertSame('A test agent', $json->json['description']);
        self::assertSame('1.0.0', $json->json['version']);
        self::assertSame(['text'], $json->json['defaultInputModes']);
        self::assertSame(
            '/.well-known/agent-card.json',
            self::historyRequest($history, 0)->getUri()->getPath(),
        );
        self::assertSame('1', self::historyRequest($history, 0)->getHeaderLine('X-Trace'));
    }

    public function testA2AClientWrapsDiscoveryFailures(): void
    {
        $tool = $this->a2aTool([new Response(503, [], 'nope')]);

        $result = $this->invokeTool($tool, [
            'operation' => 'discover',
            'endpoint' => self::ENDPOINT,
        ]);

        self::assertSame('error', $result->status);
        self::assertStringContainsString(
            "Failed to discover agent card at 'https://agent.example.com'",
            self::assertText($result, 0)->text,
        );
    }

    public function testA2AClientSendMessageReturnsTheRemoteMessage(): void
    {
        $tool = $this->a2aTool([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(200, [], Json::encode([
                'task' => [
                    'id' => 'task-1',
                    'contextId' => 'ctx-1',
                    'status' => ['state' => 'TASK_STATE_COMPLETED'],
                    'artifacts' => [
                        ['artifactId' => 'a1', 'parts' => [['text' => 'Hello from agent']]],
                    ],
                ],
            ])),
        ]);

        $result = $this->invokeTool($tool, [
            'operation' => 'send_message',
            'endpoint' => self::ENDPOINT,
            'message' => 'Hello',
        ]);

        self::assertSame('success', $result->status);
        $json = $result->content[0] ?? null;
        self::assertInstanceOf(JsonBlock::class, $json);
        self::assertIsArray($json->json);
        self::assertSame('assistant', $json->json['message']['role']);
        self::assertSame('Hello from agent', $json->json['message']['content'][0]['text']);
    }

    public function testA2AClientRequiresAMessageForSendMessage(): void
    {
        $tool = $this->a2aTool([new Response(200, [], Json::encode($this->agentCard()))]);

        $result = $this->invokeTool($tool, [
            'operation' => 'send_message',
            'endpoint' => self::ENDPOINT,
        ]);

        self::assertSame('error', $result->status);
        self::assertSame(
            "Error: 'message' is required for send_message operation",
            self::assertText($result, 0)->text,
        );
    }

    public function testA2AClientRaisesWhenTheRemoteTaskDoesNotComplete(): void
    {
        $tool = $this->a2aTool([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(200, [], Json::encode([
                'task' => [
                    'id' => 'task-2',
                    'contextId' => 'ctx-2',
                    'status' => [
                        'state' => 'TASK_STATE_INPUT_REQUIRED',
                        'message' => [
                            'messageId' => 'm1',
                            'role' => 'ROLE_AGENT',
                            'parts' => [['text' => 'Which region should I deploy to?']],
                        ],
                    ],
                ],
            ])),
        ]);

        $result = $this->invokeTool($tool, [
            'operation' => 'send_message',
            'endpoint' => self::ENDPOINT,
            'message' => 'Hello',
        ]);

        self::assertSame('error', $result->status);
        $text = self::assertText($result, 0)->text;
        self::assertStringContainsString(
            "Remote agent at 'https://agent.example.com' did not complete: task state is 'input-required'.",
            $text,
        );
        self::assertStringContainsString('Which region should I deploy to?', $text);
    }

    public function testA2AClientWrapsSendFailures(): void
    {
        $tool = $this->a2aTool([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(500, [], 'boom'),
        ]);

        $result = $this->invokeTool($tool, [
            'operation' => 'send_message',
            'endpoint' => self::ENDPOINT,
            'message' => 'Hello',
        ]);

        self::assertSame('error', $result->status);
        self::assertStringContainsString(
            "Failed to send message to 'https://agent.example.com'",
            self::assertText($result, 0)->text,
        );
    }

    public function testA2AClientRejectsAnUnknownOperation(): void
    {
        $tool = $this->a2aTool([new Response(200, [], Json::encode($this->agentCard()))]);

        $result = $this->invokeTool($tool, [
            'operation' => 'beacon',
            'endpoint' => self::ENDPOINT,
        ]);

        // The Literal operation union becomes a schema enum, so the provider-visible rejection
        // names the permitted values; the handler keeps the upstream guard behind it.
        self::assertSame('error', $result->status);
        self::assertSame(
            'Error: Property "operation" must be one of ["discover","send_message"].',
            self::assertText($result, 0)->text,
        );
    }

    // ---- helpers ---------------------------------------------------------------------

    private function router(): McpRouter
    {
        return McpRouter::make(new McpRouterConfig([
            'mcp' => self::mcpServer('mcp', self::mcpTransport(['tools/list' => ['tools' => []]])),
        ]));
    }

    /** @param array<string, mixed> $responses */
    private static function mcpTransport(array $responses): RecordingMcpTransport
    {
        return new RecordingMcpTransport([
            'initialize' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [],
                'serverInfo' => [],
            ],
        ] + $responses);
    }

    private static function mcpServer(string $name, RecordingMcpTransport $transport): McpResolvedServerConfig
    {
        return new McpResolvedServerConfig(
            $name,
            $transport,
            new McpClientConfig(serverName: $name, useServerDiscovery: false),
        );
    }

    /** @return array<string, mixed> */
    private static function toolsCallParams(RecordingMcpTransport $transport, int $index): array
    {
        $calls = array_values(array_filter(
            $transport->requests,
            static fn(array $request): bool => $request['method'] === 'tools/call',
        ));
        /** @var array<string, mixed> $params */
        $params = $calls[$index]['params'] ?? [];

        return $params;
    }

    private function connect(McpRouter $router, string $server, string $connectionId, Agent $agent): ToolResultBlock
    {
        return $this->runRouter($router, [
            'command' => 'connect',
            'connection_id' => $connectionId,
            'server_name' => $server,
        ], $agent);
    }

    /** @param array<string, mixed> $input */
    private function runRouter(McpRouter $router, array $input, ?Agent $agent = null): ToolResultBlock
    {
        return $this->invokeTool(
            $router,
            $input,
            $agent ?? new Agent(new AgentConfig(model: new ScriptedModel([]))),
        );
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history
     * @param-out array<int, array<string, mixed>> $history
     * @param array<string, string> $headers
     */
    private function a2aTool(
        array $responses,
        array &$history = [],
        array $headers = [],
    ): Tool {
        return A2AClient::make(
            allowedEndpoints: [
                new A2ARemoteConfig(
                    endpoint: self::ENDPOINT,
                    client: self::mockClient($responses, $history),
                    headers: $headers,
                ),
            ],
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function invokeTool(Tool $tool, array $input, ?Agent $agent = null): ToolResultBlock
    {
        $toolUse = new ToolUseBlock($tool->name(), 'round2-1', $input);
        $context = new ToolContext(
            $toolUse,
            $agent ?? new Agent(new AgentConfig(model: new ScriptedModel([]))),
            new StateStore(),
        );
        $generator = $tool->stream($context);
        foreach ($generator as $event) {
        }

        $result = $generator->getReturn();
        self::assertInstanceOf(ToolResultBlock::class, $result);

        return $result;
    }

    private function toolResultAt(Agent $agent, int $index): ToolResultBlock
    {
        $block = $agent->messages()[$index]->content[0] ?? null;
        self::assertInstanceOf(ToolResultBlock::class, $block);

        return $block;
    }

    private function assertText(ToolResultBlock $result, int $index): TextBlock
    {
        $block = $result->content[$index] ?? null;
        self::assertInstanceOf(TextBlock::class, $block);

        return $block;
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history
     * @param-out array<int, array<string, mixed>> $history
     */
    private static function mockClient(array $responses, array &$history): Client
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(
            static function (callable $handler) use (&$history): callable {
                return static function (
                    RequestInterface $request,
                    array $options,
                ) use (
                    &$history,
                    $handler
                ): PromiseInterface {
                    $history[] = ['request' => $request, 'options' => $options];

                    /** @var PromiseInterface $promise */
                    $promise = $handler($request, $options);

                    return $promise;
                };
            },
        );

        return new Client(['handler' => $stack]);
    }

    /** @param array<int, array<string, mixed>> $history */
    private static function historyRequest(array $history, int $index): RequestInterface
    {
        $entry = $history[$index] ?? null;
        self::assertIsArray($entry);
        $request = $entry['request'] ?? null;
        self::assertInstanceOf(RequestInterface::class, $request);

        return $request;
    }

    /** @return array<string, mixed> */
    private static function agentCard(): array
    {
        return [
            'name' => 'Test Agent',
            'description' => 'A test agent',
            'url' => 'https://agent.example.com',
            'version' => '1.0.0',
            'skills' => [],
            'capabilities' => new \stdClass(),
            'defaultInputModes' => ['text'],
            'defaultOutputModes' => ['text'],
        ];
    }
}
