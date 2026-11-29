<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Agent\CancellationSignal;

/**
 * Caller-owned, thread-safe cancellation signal for a single MCP tool call.
 *
 * Mirrors the upstream `cancel_signal` contract: a token set before the call
 * starts cancels before the MCP request is sent, and a token set while the
 * request is in flight wins over a concurrently arriving result. Remote
 * cancellation is best-effort and bounded; the shared MCP session remains
 * reusable. Call {@see self::reset()} before reusing a token for another call.
 */
final class McpCancellationToken implements CancellationSignal
{
    private bool $cancelled = false;

    public function __construct(private readonly ?CancellationSignal $signal = null)
    {
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled || ($this->signal?->isCancelled() ?? false);
    }

    public function reset(): void
    {
        $this->cancelled = false;
    }
}
