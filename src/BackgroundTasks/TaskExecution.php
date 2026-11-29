<?php

declare(strict_types=1);

namespace Strands\BackgroundTasks;

use Amp\Cancellation;
use Strands\Agent\CancellationSignal;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Interrupt\InterruptState;
use Strands\Messages\ToolUseBlock;

/** The input and runtime handles for one attempt of an in-process background task. */
final readonly class TaskExecution implements CancellationSignal
{
    public function __construct(
        public ToolUseBlock $toolUse,
        public StateStore $invocationState,
        public InterruptState $interruptState,
        public Cancellation $cancellation,
        public ?InvocationContext $invocationContext,
    ) {
    }

    public function isCancelled(): bool
    {
        return $this->cancellation->isRequested();
    }
}
