<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Tools\ToolRegistry;

final readonly class McpToolProvider
{
    public function __construct(
        private McpClient $client,
        private McpClientConfig $config = new McpClientConfig(),
    ) {
    }

    /** @return list<McpToolAdapter> */
    public function tools(): array
    {
        $tools = [];
        try {
            $remoteTools = $this->client->listTools($this->config->toolFilter);
        } catch (\Throwable $exception) {
            if (!$this->config->continueOnError) {
                throw $exception;
            }

            return [];
        }

        foreach ($remoteTools as $remoteTool) {
            $prefix = $this->config->toolNamePrefix ?? '';
            if ($prefix !== '' && strlen($prefix . $remoteTool->name) > 64) {
                $message = sprintf(
                    'MCP server <%s> tool <%s> prefixed name <%s> exceeds the 64 character limit; use a shorter prefix.',
                    $this->config->serverName,
                    $remoteTool->name,
                    $prefix . $remoteTool->name,
                );
                if (!$this->config->continueOnError) {
                    throw new \InvalidArgumentException($message);
                }

                error_log($message . ' Skipping tool (continueOnError).');
                continue;
            }

            $tools[] = McpToolAdapter::fromRemoteTool(
                $this->client,
                $remoteTool,
                $this->config,
            );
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
