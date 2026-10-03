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
