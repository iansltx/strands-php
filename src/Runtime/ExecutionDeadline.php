<?php

declare(strict_types=1);

namespace Strands\Runtime;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Revolt\EventLoop;

/** @internal Keeps a deadline alive while a task is awaiting a result with no other watchers. */
final class ExecutionDeadline
{
    private readonly DeferredCancellation $signal;
    private ?string $timer;

    public function __construct(float $seconds)
    {
        $signal = $this->signal = new DeferredCancellation();
        $this->timer = EventLoop::delay($seconds, static function () use ($signal): void {
            $signal->cancel();
        });
    }

    public function cancellation(): Cancellation
    {
        return $this->signal->getCancellation();
    }

    public function close(): void
    {
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
            $this->timer = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
