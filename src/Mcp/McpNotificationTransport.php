<?php

declare(strict_types=1);

namespace Strands\Mcp;

interface McpNotificationTransport
{
    /** @param array<string, mixed> $params */
    public function notify(string $method, array $params = []): void;
}
