<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Revolt\EventLoop;
use Strands\Runtime\CancellationBridge;

/** @internal Tracks idle and overall MCP deadlines independently. */
final class McpResponseDeadline
{
    private readonly DeferredCancellation $timeout;
    private readonly Cancellation $cancellation;
    private readonly ?CancellationBridge $bridge;
    private readonly float $end;
    private ?string $watcher = null;

    public function __construct(private readonly McpRequestOptions $options)
    {
        $this->timeout = new DeferredCancellation();
        $this->bridge = $options->cancellation === null ? null : new CancellationBridge($options->cancellation);
        $this->cancellation = $this->bridge === null ? $this->timeout->getCancellation()
            : new CompositeCancellation($this->timeout->getCancellation(), $this->bridge->cancellation());
        $this->end = $options->maxTotalTimeoutMilliseconds === null ? INF : self::now() + $options->maxTotalTimeoutMilliseconds / 1_000;
        $this->arm();
    }

    public function cancellation(): Cancellation
    {
        return $this->cancellation;
    }

    public function progress(): void
    {
        if ($this->options->resetTimeoutOnProgress && !$this->cancellation->isRequested()) {
            $this->arm();
        }
    }

    public function acknowledgeSubscription(): void
    {
        $this->cancelTimer();
        if (is_finite($this->end)) {
            $this->schedule($this->end - self::now());
        }
    }

    public function close(): void
    {
        $this->cancelTimer();
        $this->bridge?->close();
    }

    public function __destruct()
    {
        $this->close();
    }

    private function arm(): void
    {
        $this->cancelTimer();
        $this->schedule(min($this->options->timeoutMilliseconds / 1_000, $this->end - self::now()));
    }

    private function cancelTimer(): void
    {
        if ($this->watcher !== null) {
            EventLoop::cancel($this->watcher);
            $this->watcher = null;
        }
    }

    private function schedule(float $delay): void
    {
        if ($delay <= 0) {
            $this->timeout->cancel();
            return;
        }
        $timeout = $this->timeout;
        $this->watcher = EventLoop::delay($delay, static fn () => $timeout->cancel());
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
