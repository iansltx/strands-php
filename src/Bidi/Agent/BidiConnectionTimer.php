<?php

declare(strict_types=1);

namespace Strands\Bidi\Agent;

use Amp\DeferredCancellation;
use Revolt\EventLoop;
use Strands\Bidi\Models\ConnectionConfig;
use Strands\Bidi\Types\BidiConnectionWarningEvent;

/** @internal Schedules a warning and a bounded wait for a conversation turn to finish. */
final class BidiConnectionTimer
{
    /** @var list<string> */
    private array $watchers = [];
    private bool $waiting = false;

    /**
     * @param \Closure(BidiConnectionWarningEvent): void $emitWarning
     * @param \Closure(): bool $turnActive
     */
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly DeferredCancellation $cut,
        private readonly \Closure $emitWarning,
        private readonly \Closure $turnActive,
    ) {
    }

    public function arm(): void
    {
        $this->close();
        $deadline = $this->config->restartAfterSeconds;
        if (!$this->config->autoRestart || $deadline === null || $deadline <= 0 || $this->cut->isCancelled()) {
            return;
        }
        $warningAt = max($deadline - $this->config->warningLeadSeconds, 0.0);
        $this->watchers[] = EventLoop::delay($warningAt, fn () => ($this->emitWarning)(new BidiConnectionWarningEvent($deadline - $warningAt)));
        $this->watchers[] = EventLoop::delay($deadline, function (): void {
            if (!($this->turnActive)() || $this->config->turnBoundaryTimeoutSeconds === 0.0) {
                $this->cut->cancel();
                return;
            }
            $this->waiting = true;
            $this->watchers[] = EventLoop::delay($this->config->turnBoundaryTimeoutSeconds, fn () => $this->cut->cancel());
        });
    }

    public function turnProgressed(): void
    {
        if ($this->waiting && !($this->turnActive)()) {
            $this->cut->cancel();
        }
    }

    public function close(): void
    {
        foreach ($this->watchers as $watcher) {
            EventLoop::cancel($watcher);
        }
        $this->watchers = [];
        $this->waiting = false;
    }
}
