<?php

declare(strict_types=1);

namespace Strands\Mcp;

/**
 * Optional transport capability for surfacing server-pushed notifications.
 *
 * A transport that can receive notifications out of band (a streamable HTTP or
 * SSE read stream) implements this so the client can drain progress and
 * tools list-changed events between requests. Transports that cannot (stdio,
 * or a fake in tests) simply omit it and the client falls back to draining
 * notifications delivered inline with a response.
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
