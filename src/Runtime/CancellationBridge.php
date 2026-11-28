<?php

declare(strict_types=1);

namespace Strands\Runtime;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use InvalidArgumentException;
use Revolt\EventLoop;
use Strands\Agent\CancellationSignal;

/** Polling adapter for existing read-only parent signals; native Amp cancellations need no bridge. @internal */
final class CancellationBridge
{
    private readonly DeferredCancellation $source;
    private ?string $watcher = null;

    public function __construct(CancellationSignal $parent, float $pollInterval = 0.01)
    {
        if (!is_finite($pollInterval) || $pollInterval <= 0) {
            throw new InvalidArgumentException('The cancellation polling interval must be finite and positive.');
        }
        $source = $this->source = new DeferredCancellation();
        if ($parent->isCancelled()) {
            $source->cancel();
            return;
        }
        $this->watcher = EventLoop::repeat($pollInterval, static function (string $watcher) use ($source, $parent): void {
            if ($parent->isCancelled()) {
                $source->cancel();
                EventLoop::cancel($watcher);
            }
        });
        EventLoop::unreference($this->watcher);
    }

    public function cancellation(): Cancellation
    {
        return $this->source->getCancellation();
    }

    public function close(): void
    {
        if ($this->watcher !== null) {
            EventLoop::cancel($this->watcher);
            $this->watcher = null;
        }
        $this->source->cancel();
    }

    public function __destruct()
    {
        $this->close();
    }
}
