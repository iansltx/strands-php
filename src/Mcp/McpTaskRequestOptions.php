<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpTaskRequestOptions
{
    public function __construct(
        public ?int $timeoutMilliseconds = null,
        public ?McpCancellationToken $cancellation = null,
    ) {
        if ($timeoutMilliseconds !== null && $timeoutMilliseconds < 1) {
            throw new \InvalidArgumentException('MCP task request timeout must be positive.');
        }
    }
}
