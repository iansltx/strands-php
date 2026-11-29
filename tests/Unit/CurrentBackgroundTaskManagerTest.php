<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use PHPUnit\Framework\TestCase;
use Strands\Agent\StateStore;
use Strands\BackgroundTasks\BackgroundTask;
use Strands\BackgroundTasks\InProcessTaskManager;
use Strands\BackgroundTasks\TaskExecution;
use Strands\BackgroundTasks\TaskStatus;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;

use function Amp\delay;

final class CurrentBackgroundTaskManagerTest extends TestCase
{
    public function testWorkOverlapsAndQueuedJobsRespectTheConfiguredPhysicalLimit(): void
    {
        $manager = new InProcessTaskManager(maxConcurrency: 2);
        $entered = new DeferredFuture();
        $release = new DeferredFuture();
        $running = 0;
        $peak = 0;
        $work = static function (TaskExecution $context) use (
            &$running,
            &$peak,
            $entered,
            $release,
        ): ToolResultBlock {
            $running++;
            $peak = max($running, $peak);
            if ($running === 2 && !$entered->isComplete()) {
                $entered->complete(null);
            }
            try {
                $release->getFuture()->await($context->cancellation);
                return new ToolResultBlock($context->toolUse->toolUseId, 'success', [new TextBlock('done')]);
            } finally {
                $running--;
            }
        };
        try {
            $tasks = [];
            foreach (['first', 'second', 'third'] as $id) {
                $tasks[] = $manager->submit(new ToolUseBlock('work', $id), new StateStore(), $work);
            }
            $entered->getFuture()->await(new TimeoutCancellation(2));
            self::assertSame(TaskStatus::Queued, $manager->get($tasks[2]->id)->status);
            $release->complete(null);
            $manager->waitForNextSettlement();
            foreach ($tasks as $task) {
                self::assertSame(TaskStatus::Completed, $manager->wait($task->id)->status);
            }
            self::assertSame(2, $peak);
        } finally {
            $manager->close();
        }
    }

    public function testTimedOutWorkKeepsItsSlotUntilTheCallbackReturns(): void
    {
        $manager = new InProcessTaskManager(maxConcurrency: 1, timeoutSeconds: 0.01);
        try {
            $slow = $manager->submit(new ToolUseBlock('slow', 'one'), new StateStore(), static function (): ToolResultBlock {
                delay(0.06);
                return new ToolResultBlock('one', 'success', []);
            });
            $next = $manager->submit(new ToolUseBlock('next', 'two'), new StateStore(), static fn (): ToolResultBlock =>
                new ToolResultBlock('two', 'success', [new TextBlock('next done')]));

            $failed = $manager->wait($slow->id, new TimeoutCancellation(2));
            self::assertSame(TaskStatus::Failed, $failed->status);
            self::assertSame('timeout', $failed->error['type'] ?? null);
            self::assertSame(TaskStatus::Queued, $manager->get($next->id)->status);
            self::assertSame(TaskStatus::Completed, $manager->wait($next->id, new TimeoutCancellation(2))->status);
            self::assertSame(TaskStatus::Failed, $manager->get($slow->id)->status);
        } finally {
            $manager->close();
        }
    }

    public function testToolAbortIsDistinctFromATimeoutOrAnErrorMessage(): void
    {
        $manager = new InProcessTaskManager();
        try {
            $outcomes = [
                [new CancelledException(), TaskStatus::Cancelled, null],
                [new CancelledException(new TimeoutException()), TaskStatus::Failed, 'tool_error'],
                [new \RuntimeException('The operation was cancelled'), TaskStatus::Failed, 'tool_error'],
            ];
            foreach ($outcomes as [$error, $status, $failure]) {
                $task = $manager->submit(
                    new ToolUseBlock('work', 'one'),
                    new StateStore(),
                    static fn (): ToolResultBlock => new ToolResultBlock('one', 'error', [], $error),
                );
                $settled = $manager->wait($task->id, new TimeoutCancellation(2));
                self::assertSame($status, $settled->status);
                self::assertSame($failure, $settled->error['type'] ?? null);
            }

            $thrown = $manager->submit(new ToolUseBlock('work', 'two'), new StateStore(), static function (): never {
                throw new CancelledException();
            });
            self::assertSame(TaskStatus::Cancelled, $manager->wait($thrown->id)->status);
        } finally {
            $manager->close();
        }
    }

    public function testScopedInterruptResumesAndLostWorkRestoresAsFailed(): void
    {
        $manager = new InProcessTaskManager();
        $restored = new InProcessTaskManager();
        try {
            $task = $manager->submit(new ToolUseBlock('approval', 'one'), new StateStore(), static function (
                TaskExecution $context,
            ): ToolResultBlock {
                $interrupt = $context->interruptState->registerIfAbsent(new Interrupt('approval', 'confirm'));
                if ($interrupt->response === null) {
                    throw new InterruptException($interrupt);
                }
                self::assertSame(false, $interrupt->response);
                return new ToolResultBlock('one', 'success', [new TextBlock('handled')]);
            });
            $paused = $manager->wait($task->id);
            self::assertSame(TaskStatus::InputRequired, $paused->status);
            $restored->restore([BackgroundTask::fromArray(Json::decodeObject(Json::encode($paused)))]);
            self::assertSame(TaskStatus::Failed, $restored->get($task->id)->status);
            self::assertSame('execution_error', $restored->get($task->id)->error['type'] ?? null);

            $manager->resume($task->id, [$paused->interrupts[0]->id => false]);
            self::assertSame(TaskStatus::Completed, $manager->wait($task->id)->status);
            $manager->remove([$task->id]);
            self::assertSame([], $manager->list());
        } finally {
            $manager->close();
            $restored->close();
        }
    }
}
