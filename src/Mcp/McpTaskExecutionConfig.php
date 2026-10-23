<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpTaskExecutionConfig
{
    public function __construct(
        public int $ttlMilliseconds = 60_000,
        public int $pollTimeoutSeconds = 300,
        public int $pollIntervalMilliseconds = 1_000,
        public string $createMethod = 'tools/call_as_task',
        public string $getMethod = 'tasks/get',
        public string $resultMethod = 'tasks/get_result',
        public int $requestTimeoutMilliseconds = 60_000,
    ) {
        if ($requestTimeoutMilliseconds < 1) {
            throw new \InvalidArgumentException('MCP task request timeout must be positive.');
        }

        if ($ttlMilliseconds < 1) {
            throw new \InvalidArgumentException('MCP task TTL must be at least one millisecond.');
        }

        if ($pollTimeoutSeconds < 1) {
            throw new \InvalidArgumentException('MCP task poll timeout must be at least one second.');
        }

        if ($pollIntervalMilliseconds < 1) {
            throw new \InvalidArgumentException('MCP task poll interval must be at least one millisecond.');
        }

        foreach ([$createMethod, $getMethod, $resultMethod] as $method) {
            if ($method === '') {
                throw new \InvalidArgumentException('MCP task JSON-RPC method names must not be empty.');
            }
        }
    }
}
