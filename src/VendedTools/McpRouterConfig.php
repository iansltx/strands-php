<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Mcp\McpConfigLoader;
use Strands\Mcp\McpResolvedServerConfig;
use Strands\Tools\ToolName;

/**
 * Developer-set configuration for the mcp_router tool.
 *
 * `servers` is the allowlist the model picks from by name. Each entry is either a raw
 * camelCase server config (command/args/env/cwd/url/headers/transport/prefix/...) that is
 * resolved lazily per `connect` call through {@see McpConfigLoader::resolve()}, mirroring the
 * upstream `MCPClient.load_servers({server_name: config})` call, or an already resolved
 * {@see McpResolvedServerConfig} that carries its own transport.
 */
final readonly class McpRouterConfig
{
    /** Default tool name shown to the model. */
    public const DEFAULT_NAME = 'mcp_router';

    /** Default per-agent connection cap. */
    public const DEFAULT_MAX_CONNECTIONS = 10;

    /**
     * @param array<string, array<string, mixed>|McpResolvedServerConfig> $servers
     */
    public function __construct(
        public array $servers,
        public string $name = self::DEFAULT_NAME,
        public ?string $description = null,
        public int $maxConnections = self::DEFAULT_MAX_CONNECTIONS,
    ) {
        ToolName::assertValid($name);

        if ($servers === []) {
            throw new \InvalidArgumentException(
                '`servers` must not be empty; the mcp_router tool requires at least one server',
            );
        }

        if ($maxConnections < 1) {
            throw new \InvalidArgumentException(
                '`max_connections` must be at least 1',
            );
        }

        foreach ($servers as $serverName => $server) {
            if (!is_string($serverName) || $serverName === '') {
                throw new \InvalidArgumentException(
                    'MCP server names must be non-empty strings.',
                );
            }

            if (!is_array($server) && !$server instanceof McpResolvedServerConfig) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'MCP server "%s" must be a raw config array or a McpResolvedServerConfig.',
                        $serverName,
                    ),
                );
            }
        }
    }

    /** Description shown to the model, defaulting to one that lists the permitted servers. */
    public function resolveDescription(): string
    {
        if ($this->description !== null) {
            return $this->description;
        }

        $permitted = [];
        $names = array_keys($this->servers);
        sort($names);
        foreach ($names as $serverName) {
            $permitted[] = sprintf("'%s'", (string) $serverName);
        }

        return sprintf(
            '%s Permitted server names: %s.',
            McpRouter::DESCRIPTION,
            implode(', ', $permitted),
        );
    }

    /** Permitted server names, sorted, for error messages. */
    public function permittedServerNames(): string
    {
        $names = array_keys($this->servers);
        sort($names);

        return implode(', ', array_map(strval(...), $names));
    }

    /**
     * Resolve the configured server into a client.
     *
     * Raw configs go through McpConfigLoader::resolve() for the single requested server, which
     * is the PHP analogue of the upstream per-connect MCPClient.load_servers() call. Resolution
     * failures collapse to null so the caller can raise the upstream "failed to initialise" error,
     * matching the upstream loader which logs and skips an unusable server.
     */
    public function client(string $serverName): ?McpResolvedServerConfig
    {
        $server = $this->servers[$serverName] ?? null;
        if ($server instanceof McpResolvedServerConfig) {
            return $server;
        }

        if (!is_array($server)) {
            return null;
        }

        try {
            return McpConfigLoader::resolve([$serverName => $server])[$serverName] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }
}
