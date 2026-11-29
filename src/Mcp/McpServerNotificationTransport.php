<?php

declare(strict_types=1);

namespace Strands\Mcp;

/**
 * Optional transport capability for surfacing server-pushed notifications.
 *
 * Allows the client to drain progress, tool list changes, and other notifications
 * received while reading the transport stream.
 */
interface McpServerNotificationTransport
{
    /**
     * Return and clear any notifications received since the last drain.
     *
     * @return list<array{method: string, params: array<string, mixed>}>
     */
    public function drainNotifications(): array;
}
