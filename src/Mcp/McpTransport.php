<?php

declare(strict_types=1);

namespace Strands\Mcp;

interface McpTransport
{
    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function request(string $method, array $params = []): array;
}
