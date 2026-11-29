<?php

declare(strict_types=1);

namespace Strands\BackgroundTasks;

use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Closure;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Interrupt\InterruptState;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

/** @internal */
final class TaskRecord
{
    public BackgroundTask $task;
    public readonly InterruptState $interruptState;
    public readonly DeferredCancellation $cancellation;

    /** @var DeferredFuture<BackgroundTask> */
    public DeferredFuture $settled;

    /** @param Closure(TaskExecution): ToolResultBlock $execute */
    public function __construct(
        string $id,
        string $timestamp,
        public readonly ToolUseBlock $toolUse,
        public readonly StateStore $invocationState,
        public readonly ?InvocationContext $invocationContext,
        public readonly Closure $execute,
    ) {
        $this->task = new BackgroundTask($id, $toolUse->toolUseId, $toolUse->name, TaskStatus::Queued, $timestamp, $timestamp);
        $this->interruptState = new InterruptState();
        $this->cancellation = new DeferredCancellation();
        $this->settled = new DeferredFuture();
    }

    public function prefix(): string
    {
        return 'v1:background_task:' . $this->task->id . ':';
    }
}
