<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Generator;
use Strands\Agent\LocalAgent;
use Strands\Mcp\McpClient;
use Strands\Mcp\McpToolResult;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;
use Strands\Tools\SchemaValidator;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

/**
 * Agent-callable MCP router tool.
 *
 * Ported from the upstream `make_mcp_router` factory. The tool exposes five commands —
 * connect, list_connections, list_tools, call_tool, disconnect — letting an agent open named
 * connections to MCP servers, inspect active connections, discover their tools, invoke them, and
 * close the connections. Servers are bound to a developer-set allowlist held in
 * {@see McpRouterConfig}; the model picks from it by name.
 *
 * Connections are isolated per agent and persist across invocations. They are closed when the
 * model calls `disconnect` explicitly, or dropped when the agent itself is garbage collected:
 * the per-agent connection table lives in a \WeakMap keyed by the agent, so the entry and the
 * client it holds are released together. Upstream additionally installs a weakref.finalize
 * callback that stops each client from a background thread; that step is intentionally omitted
 * here because the client, its transport, and its process handles are all owned by the WeakMap
 * value and become unreachable at the same moment.
 */
final class McpRouter implements Tool
{
    /** Description for the mcp_router tool shown to the model. */
    public const DESCRIPTION =
        'Connects to Model Context Protocol (MCP) servers at runtime to discover and invoke their tools. '
        . "'connect' opens a connection to a permitted server. "
        . "'list_connections' returns all currently open connection IDs. "
        . "'list_tools' returns the tools the connected server exposes, including their names and input schemas. "
        . "'call_tool' invokes a named tool on a connected server and returns its result. "
        . "'disconnect' closes a connection. "
        . 'Multiple servers can be connected simultaneously. '
        . 'Use connection_id to identify which connection to use for list_tools, call_tool, and disconnect.';

    /** Marker returned by a successful disconnect. */
    private const DISCONNECTED_MESSAGE = 'Successfully disconnected';

    /** @var \WeakMap<LocalAgent, array<string, McpClient>> */
    private \WeakMap $connections;

    /** @var \WeakMap<McpClient, array<array-key, true>> */
    private \WeakMap $listedTools;

    public function __construct(private readonly McpRouterConfig $config)
    {
        $this->connections = new \WeakMap();
        $this->listedTools = new \WeakMap();
    }

    /**
     * Create an agent-callable MCP router tool bound to a developer-set server allowlist.
     *
     * Args: config — the server allowlist, tool name, description, and per-agent connection cap.
     */
    public static function make(McpRouterConfig $config): self
    {
        return new self($config);
    }

    public function name(): string
    {
        return $this->config->name;
    }

    public function description(): string
    {
        return $this->config->resolveDescription();
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec(
            $this->name(),
            $this->description(),
            [
                'type' => 'object',
                'properties' => [
                    'command' => [
                        'type' => 'string',
                        'enum' => array_map(
                            static fn(McpRouterCommand $command): string => $command->value,
                            McpRouterCommand::cases(),
                        ),
                        'description' => 'The operation to perform: ``connect``, ``list_connections``, '
                            . '``list_tools``, ``call_tool``, ``disconnect``.',
                    ],
                    'connection_id' => [
                        'type' => 'string',
                        'description' => 'A descriptive name for this connection, required for all commands '
                            . "except ``list_connections``. Must be unique per agent. Reusing an active id is "
                            . 'rejected.',
                    ],
                    'server_name' => [
                        'type' => 'string',
                        'description' => 'Server name to connect to, required for ``connect``.',
                    ],
                    'tool_name' => [
                        'type' => 'string',
                        'description' => 'Tool name to invoke, required for ``call_tool``.',
                    ],
                    'arguments' => [
                        'type' => 'object',
                        'description' => 'Arguments to pass to the invoked tool, for ``call_tool``.',
                    ],
                ],
                'required' => ['command'],
            ],
        );
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        /** @var list<ToolStreamEvent> $noEvents */
        $noEvents = [];
        yield from $noEvents;

        $input = $context->toolUse->input;
        if (!is_array($input)) {
            $input = [];
        }

        /** @var array<string, mixed> $input */
        try {
            // Parsed ahead of schema validation: the command is the union's discriminator and the
            // upstream message names the offending value.
            $command = $this->command($input['command'] ?? null);
            $validationError = SchemaValidator::validate($input, $this->spec()->inputSchema);
            if ($validationError !== null) {
                return new ToolResultBlock(
                    toolUseId: $context->toolUse->toolUseId,
                    status: 'error',
                    content: [new TextBlock('Error: ' . $validationError)],
                );
            }

            $blocks = $this->dispatch($command, $input, $context->agent);
        } catch (\Throwable $exception) {
            return new ToolResultBlock(
                toolUseId: $context->toolUse->toolUseId,
                status: 'error',
                content: [new TextBlock('Error: ' . $exception->getMessage())],
                error: $exception,
            );
        }

        return new ToolResultBlock(
            toolUseId: $context->toolUse->toolUseId,
            status: 'success',
            content: $blocks,
        );
    }

    /**
     * Parse the command union, raising the upstream error for an unrecognised command.
     *
     * Parsing happens ahead of schema validation because the command is the union's discriminator:
     * the upstream message names the offending value, which the generic schema violation does not.
     */
    private function command(mixed $rawCommand): McpRouterCommand
    {
        if (is_string($rawCommand)) {
            $command = McpRouterCommand::tryFrom($rawCommand);
            if ($command instanceof McpRouterCommand) {
                return $command;
            }
        }

        throw new McpRouterToolError(
            sprintf('Unknown command: %s', is_string($rawCommand) ? $rawCommand : get_debug_type($rawCommand)),
        );
    }

    /**
     * Route one command to the matching per-agent connection.
     *
     * @param array<string, mixed> $input
     * @return list<ContentBlock>
     */
    private function dispatch(McpRouterCommand $command, array $input, LocalAgent $agent): array
    {
        if ($command === McpRouterCommand::ListConnections) {
            $ids = array_keys($this->connectionsFor($agent));
            sort($ids);

            return [new TextBlock(implode(', ', $ids))];
        }

        $connectionId = $this->optionalString($input, 'connection_id');
        if ($connectionId === null || $connectionId === '') {
            throw new McpRouterToolError(
                "`connection_id` is required for all commands except 'list_connections'",
            );
        }

        if ($command === McpRouterCommand::Connect) {
            $serverName = $this->optionalString($input, 'server_name');
            if ($serverName === null || $serverName === '') {
                throw new McpRouterToolError("`server_name` is required for command='connect'");
            }

            return [new TextBlock($this->connect($agent, $serverName, $connectionId))];
        }

        $connections = $this->connectionsFor($agent);
        $client = $connections[$connectionId] ?? null;
        if (!$client instanceof McpClient) {
            throw new McpRouterToolError(
                sprintf('No active connection for id %s', var_export($connectionId, true)),
            );
        }

        if ($command === McpRouterCommand::ListTools) {
            return [new JsonBlock($this->listTools($client))];
        }

        if ($command === McpRouterCommand::CallTool) {
            $toolName = $this->optionalString($input, 'tool_name');
            if ($toolName === null || $toolName === '') {
                throw new McpRouterToolError("`tool_name` is required for command='call_tool'");
            }

            return $this->callTool($client, $connectionId, $toolName, $input['arguments'] ?? null);
        }

        // Disconnect. The map value is an array copy, so the eviction is written back.
        unset($connections[$connectionId]);
        unset($this->listedTools[$client]);
        $this->connections[$agent] = $connections;
        $this->stopClient($client);

        return [new TextBlock(self::DISCONNECTED_MESSAGE)];
    }

    /**
     * Open a connection to an allowlisted server and register it under the agent.
     *
     * The cap and duplicate checks run after the client starts so a half-open connection is
     * never registered, mirroring the upstream ordering that avoids the awaits a race would
     * otherwise open up.
     */
    private function connect(LocalAgent $agent, string $serverName, string $connectionId): string
    {
        if (!array_key_exists($serverName, $this->config->servers)) {
            throw new McpRouterToolError(
                sprintf(
                    'Server %s is not on the MCP server allowlist: %s',
                    var_export($serverName, true),
                    $this->config->permittedServerNames(),
                ),
            );
        }

        $resolved = $this->config->client($serverName);
        if ($resolved === null) {
            throw new McpRouterToolError(
                sprintf(
                    'Server %s failed to initialise; check the server config',
                    var_export($serverName, true),
                ),
            );
        }

        $client = $resolved->client();
        try {
            $client->start();
        } catch (\Throwable $exception) {
            $this->stopClient($client);

            throw $exception;
        }

        if (!isset($this->connections[$agent])) {
            $this->connections[$agent] = [];
        }
        $connections = $this->connections[$agent];

        if (count($connections) >= $this->config->maxConnections) {
            $this->stopClient($client);
            $activeIds = array_keys($connections);
            sort($activeIds);

            throw new McpRouterToolError(
                sprintf(
                    'Connection limit of %d reached. '
                    . 'Disconnect one of the active connections before opening a new one. '
                    . 'Active connection_ids: %s',
                    $this->config->maxConnections,
                    implode(', ', $activeIds),
                ),
            );
        }

        if (array_key_exists($connectionId, $connections)) {
            $this->stopClient($client);

            throw new McpRouterToolError(
                sprintf(
                    'Connection %s already exists. Disconnect it first or use a different connection_id.',
                    var_export($connectionId, true),
                ),
            );
        }

        $connections[$connectionId] = $client;
        $this->connections[$agent] = $connections;

        return sprintf(
            'Successfully connected to %s as %s',
            $serverName,
            var_export($connectionId, true),
        );
    }

    /**
     * Aggregate the server's tool pages into agent-facing specs.
     *
     * Each spec carries the UNPREFIXED remote MCP tool name so `call_tool` accepts it verbatim,
     * even when the server config sets a toolNamePrefix that the adapter layer would normally
     * apply to the agent-facing name.
     *
     * @return list<array<string, mixed>>
     */
    private function listTools(McpClient $client): array
    {
        $specs = [];
        $names = [];
        foreach ($client->listTools() as $tool) {
            $spec = $tool->toArray();
            $spec['name'] = $tool->name;
            $spec['description'] = $tool->description !== ''
                ? $tool->description
                : sprintf('Tool which performs %s', $tool->name);
            $specs[] = $spec;
            $names[$tool->name] = true;
        }
        $this->listedTools[$client] = $names;

        return $specs;
    }

    /**
     * Invoke a remote tool and surface its result blocks.
     *
     * An MCP-level failure keeps the server's content and flips the tool result to `error`,
     * matching the upstream MCPToolResult status propagation.
     *
     * @return list<ContentBlock>
     */
    private function callTool(McpClient $client, string $connectionId, string $toolName, mixed $arguments): array
    {
        if (!isset($this->listedTools[$client][$toolName])) {
            $this->listTools($client);
            if (!isset($this->listedTools[$client][$toolName])) {
                throw new McpRouterToolError(sprintf(
                    'Tool %s is unavailable on connection %s. Call list_tools to see the tools you can call.',
                    var_export($toolName, true),
                    var_export($connectionId, true),
                ));
            }
        }
        if (!is_array($arguments)) {
            $arguments = [];
        }

        /** @var array<string, mixed> $arguments */
        $result = $client->callTool($toolName, $arguments);

        return $this->resultBlocks($result, $toolName);
    }

    /** @return list<ContentBlock> */
    private function resultBlocks(McpToolResult $result, string $toolName): array
    {
        if ($result->isError) {
            throw new McpRouterToolError(
                sprintf('Error: %s', $this->resultText($result, $toolName)),
            );
        }

        if ($result->content === []) {
            return [new TextBlock('')];
        }

        return $result->content;
    }

    private function resultText(McpToolResult $result, string $toolName): string
    {
        $texts = [];
        foreach ($result->content as $block) {
            if ($block instanceof TextBlock) {
                $texts[] = $block->text;
            } elseif ($block instanceof JsonBlock) {
                $texts[] = Json::stringify($block->json);
            }
        }

        $text = trim(implode(' ', $texts));

        return $text !== '' ? $text : sprintf('%s reported an error with no detail', $toolName);
    }

    /** @return array<string, McpClient> */
    private function connectionsFor(LocalAgent $agent): array
    {
        if (!isset($this->connections[$agent])) {
            return [];
        }

        return $this->connections[$agent];
    }

    private function stopClient(McpClient $client): void
    {
        try {
            $client->close();
        } catch (\Throwable) {
            // Stopping is best effort: a failed close must not mask the caller's outcome.
        }
    }

    /** @param array<string, mixed> $input */
    private function optionalString(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
