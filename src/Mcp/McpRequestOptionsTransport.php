<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** Optional capability for transports that can enforce per-request timeouts and routing headers. */
interface McpRequestOptionsTransport extends McpTransport
{
    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function requestWithOptions(string $method, array $params, McpRequestOptions $options): array;
}
