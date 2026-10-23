<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpRequestOptions
{
    /** @param array<string, string> $headers */
    public function __construct(public int $timeoutMilliseconds, public array $headers = [])
    {
        if ($timeoutMilliseconds < 1) {
            throw new \InvalidArgumentException('MCP request timeout must be positive.');
        }
    }
}
