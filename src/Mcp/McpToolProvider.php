<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Tools\ToolRegistry;

final readonly class McpToolProvider
{
    private McpClientConfig $config;

    public function __construct(
        private McpClient $client,
        ?McpClientConfig $config = null,
    ) {
        $this->config = $config ?? ($client instanceof TransportMcpClient ? $client->config : new McpClientConfig());
    }

    public function client(): McpClient
    {
        return $this->client;
    }

    /** @return list<McpToolAdapter> */
    public function tools(): array
    {
        try {
            $remoteTools = $this->client->listTools($this->config->toolFilter);
        } catch (\Throwable $exception) {
            if (!$this->config->continueOnError) {
                throw $exception;
            }

            return [];
        }

        return $this->adapt($remoteTools);
    }

    /**
     * @internal
     * @param list<McpTool> $remoteTools
     * @return list<McpToolAdapter>
     */
    public function adapt(array $remoteTools, bool $refresh = false): array
    {
        $tools = [];
        foreach ($remoteTools as $remoteTool) {
            if ($refresh && $this->config->toolFilter?->allows($remoteTool) === false) {
                continue;
            }
            $prefix = $this->config->toolNamePrefix ?? '';
            if ($prefix !== '' && strlen($prefix . $remoteTool->name) > 64) {
                $message = sprintf(
                    'MCP server <%s> tool <%s> prefixed name <%s> exceeds the 64 character limit; use a shorter prefix.',
                    $this->config->serverName,
                    $remoteTool->name,
                    $prefix . $remoteTool->name,
                );
                if (!$refresh && !$this->config->continueOnError) {
                    throw new \InvalidArgumentException($message);
                }

                error_log($message . ' Skipping tool.');
                continue;
            }

            try {
                $tools[] = McpToolAdapter::fromRemoteTool($this->client, $remoteTool, $this->config);
            } catch (\InvalidArgumentException $error) {
                if (!$refresh) {
                    throw $error;
                }
                error_log('Skipping refreshed MCP tool: ' . $error->getMessage());
            }
        }

        return $tools;
    }

    public function register(ToolRegistry $registry): ToolRegistry
    {
        foreach ($this->tools() as $tool) {
            $registry->add($tool);
        }

        return $registry;
    }

    public function registry(?ToolRegistry $registry = null): ToolRegistry
    {
        return $this->register($registry ?? new ToolRegistry());
    }

    public function close(): void
    {
        $this->client->close();
    }
}
