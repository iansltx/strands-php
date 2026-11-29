<?php

declare(strict_types=1);

namespace Strands\Mcp;

interface McpNotificationListenerTransport extends McpServerNotificationTransport
{
    /** @param (\Closure(): void)|null $listener Called when queued notifications are ready to drain. */
    public function setNotificationListener(?\Closure $listener): void;
}
