<?php

declare(strict_types=1);

namespace Strands\Bidi\Agent;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\Future;
use Amp\Pipeline\DisposedException;
use Amp\Pipeline\Queue;
use Amp\Sync\LocalSemaphore;
use Generator;
use Strands\Agent\StateStore;
use Strands\Bidi\Models\ConnectionTimeoutError;
use Strands\Bidi\Types\BidiBargeInEvent;
use Strands\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Bidi\Types\BidiConnectionStartEvent;
use Strands\Bidi\Types\BidiConnectionStopEvent;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiToolMetadata;
use Strands\Bidi\Types\BidiToolResultMessageEvent;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Bidi\Types\BidiUsageEvent;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Runtime\TaskGroup;
use Strands\Runtime\TaskPool;

/** @internal */
final class BidiReceiveTasks
{
    /** @var Queue<BidiOutputEvent> */
    private readonly Queue $queue;
    private readonly TaskPool $tasks;
    private readonly BidiConversation $conversation;
    private readonly DeferredCancellation $failed;
    private readonly LocalSemaphore $toolSlots;
    private int $pendingBatches = 0;
    private bool $readerDone = false;
    private string $connectionId = 'unknown';

    public function __construct(
        private readonly BidiAgent $agent,
        private readonly StateStore $invocationState,
        private readonly Cancellation $connectionCancellation,
        int $toolConcurrency,
        private readonly ?BidiSessionTrace $trace = null,
    ) {
        if ($toolConcurrency < 1) {
            throw new \InvalidArgumentException('Bidi tool concurrency must be positive.');
        }
        $this->queue = new Queue(64);
        // The reader owns one lane so tool execution cannot delay live audio or VAD events.
        $this->tasks = new TaskPool($toolConcurrency + 1, 64);
        $this->toolSlots = new LocalSemaphore($toolConcurrency);
        $this->conversation = new BidiConversation($agent);
        $this->failed = new DeferredCancellation();
    }

    /** @return Generator<int, BidiOutputEvent, mixed, void> */
    public function events(?Cancellation $caller = null): Generator
    {
        $iterator = $this->queue->iterate();
        $this->tasks->spawn($this->read(...));
        try {
            while ($iterator->continue($caller)) {
                yield $iterator->getValue();
            }
        } finally {
            $iterator->dispose();
            $this->tasks->close();
        }
    }

    private function read(Cancellation $task): void
    {
        $cancellation = new CompositeCancellation($task, $this->connectionCancellation, $this->failed->getCancellation());
        $scope = $this->trace?->activate();
        try {
            while (($restart = $this->readConnection($cancellation)) !== null) {
                $cancellation->throwIfRequested();
                $this->closePending();
                $this->emit($restart);
                $this->agent->restartConnection($restart, $cancellation);
            }
        } catch (DisposedException) {
        } catch (\Throwable $error) {
            if (!$error instanceof CancelledException || !$cancellation->isRequested()) {
                $this->fail($error);
            }
        } finally {
            try {
                $this->closePending();
            } catch (\Throwable $error) {
                $this->fail($error);
            } finally {
                $this->readerDone = true;
                $scope?->detach();
                $this->finishQueue();
            }
        }
    }

    private function readConnection(Cancellation $session): ?BidiConnectionRestartEvent
    {
        $config = $this->agent->connectionConfig();
        $cut = new DeferredCancellation();
        $timer = new BidiConnectionTimer($config, $cut, $this->offer(...), $this->agent->turnInProgress(...));
        $cancellation = new CompositeCancellation($session, $cut->getCancellation());
        $timer->arm();
        $failure = null;
        try {
            foreach ($this->agent->model()->receive($cancellation) as $event) {
                $cancellation->throwIfRequested();
                if ($event instanceof BidiConnectionStartEvent) {
                    $this->connectionId = $event->connectionId;
                    $timer->arm();
                }
                $this->handleEvent($event);
                if ($event instanceof BidiConnectionStopEvent) {
                    return null;
                }
                $timer->turnProgressed();
            }
        } catch (ConnectionTimeoutError $error) {
            $failure = $error;
            if ($config->autoRestart && !$session->isRequested()) {
                return new BidiConnectionRestartEvent('timeout', $error, $this->agent->turnInProgress());
            }
            throw $error;
        } catch (CancelledException $error) {
            if (!$cut->isCancelled() || $session->isRequested()) {
                throw $error;
            }
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            $timer->close();
            $this->trace?->endResponse($failure);
        }

        return $cut->isCancelled() && !$session->isRequested()
            ? new BidiConnectionRestartEvent('scheduled', turnInterrupted: $this->agent->turnInProgress())
            : null;
    }

    private function handleEvent(BidiOutputEvent $event): void
    {
        $this->trace?->observe($event);
        $this->agent->observeTurn($event);
        if ($event instanceof BidiUsageEvent) {
            $this->agent->eventLoopMetrics()->updateUsage($event->normalizedUsage());
        }
        if ($event instanceof BidiBargeInEvent) {
            $this->conversation->closePending(assistantOnly: true);
        }
        if ($event instanceof BidiConnectionRestartEvent) {
            $this->closePending();
            $this->agent->persistSession();
        }
        $complete = $this->conversation->process($event);
        if ($event instanceof BidiToolUseBlocksEvent && $event->toolUses !== []) {
            $this->recordDispatch($event->toolUses);
        }
        $this->emit($event);
        if ($complete !== null) {
            $this->emit($complete);
        }
        if ($event instanceof BidiToolUseBlocksEvent && $event->toolUses !== []) {
            $this->startToolBatch($event->toolUses);
        }
    }

    public function closePending(): void
    {
        $this->conversation->closePending();
    }

    /** @param non-empty-list<ToolUseBlock> $uses */
    private function recordDispatch(array $uses): void
    {
        $pending = array_map(static fn (ToolUseBlock $use): ToolResultBlock => new ToolResultBlock(
            $use->toolUseId,
            'success',
            [new TextBlock('Tool call started. Its result will follow in a separate tool exchange.')],
        ), $uses);
        $this->agent->appendMessages(
            new Message(Role::Assistant, $uses),
            new BidiToolMetadata('tool_dispatch')->applyTo(new Message(Role::User, $pending)),
        );
    }

    /** @param non-empty-list<ToolUseBlock> $uses */
    private function startToolBatch(array $uses): void
    {
        if (count($uses) > 64) {
            throw new \UnexpectedValueException('A Bidi model returned more than 64 tool calls in one batch.');
        }
        $this->pendingBatches++;
        $this->tasks->spawn(function (Cancellation $task) use ($uses): void {
            $cancellation = new CompositeCancellation($task, $this->connectionCancellation, $this->failed->getCancellation());
            try {
                $this->runTools($uses, $cancellation);
            } catch (DisposedException) {
            } catch (\Throwable $error) {
                if (!$error instanceof CancelledException || !$cancellation->isRequested()) {
                    $this->fail($error);
                }
            } finally {
                $this->pendingBatches--;
                $this->finishQueue();
            }
        });
    }

    /** @param non-empty-list<ToolUseBlock> $uses */
    private function runTools(array $uses, Cancellation $cancellation): void
    {
        $pending = new TaskGroup(count($uses))->run(function (TaskGroup $group) use ($uses): array {
            return array_map(fn (ToolUseBlock $use): Future => $group->spawn(
                fn (Cancellation $cancellation): ToolResultBlock => $this->runTool($use, $cancellation),
            ), $uses);
        }, $cancellation);
        $results = array_map(static fn (Future $future): ToolResultBlock => $future->await(), $pending);
        $cancellation->throwIfRequested();
        $message = new BidiToolMetadata('tool_result')->applyTo(new Message(Role::User, $results));
        $this->agent->appendMessages(new Message(Role::Assistant, $uses), $message);
        $this->emit(new BidiToolResultMessageEvent($message));

        if ($this->agent->shouldStopAfterTools()) {
            $this->emit(new BidiConnectionStopEvent($this->connectionId, 'user_request'));
            $this->agent->cancel();
        } else {
            $this->agent->sendToolResults($results);
        }
    }

    private function runTool(ToolUseBlock $use, Cancellation $cancellation): ToolResultBlock
    {
        $lock = $this->toolSlots->acquire();
        $span = null;
        $scope = null;
        $result = null;
        $failure = null;
        try {
            $cancellation->throwIfRequested();
            $span = $this->trace?->tool($use);
            $scope = $span?->activate();
            $events = $this->agent->toolExecutor()->stream($this->agent, $use, $this->invocationState);
            foreach ($events as $_event) {
                $cancellation->throwIfRequested();
            }

            $result = $events->getReturn();
            return $result;
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            $scope?->detach();
            try {
                $this->trace?->endTool($span, $result, $failure);
            } finally {
                $lock->release();
            }
        }
    }

    private function emit(BidiOutputEvent $event): void
    {
        if (!$this->queue->isComplete() && !$this->queue->isDisposed()) {
            $this->queue->push($event);
        }
    }

    private function offer(BidiOutputEvent $event): void
    {
        if (!$this->queue->isComplete() && !$this->queue->isDisposed()) {
            $this->queue->pushAsync($event)->ignore();
        }
    }

    private function finishQueue(): void
    {
        if ($this->readerDone && $this->pendingBatches === 0 && !$this->queue->isComplete() && !$this->queue->isDisposed()) {
            $this->queue->complete();
        }
    }

    private function fail(\Throwable $error): void
    {
        $this->trace?->noteFailure($error);
        if (!$this->queue->isComplete() && !$this->queue->isDisposed()) {
            $this->queue->error($error);
        }
        $this->failed->cancel($error);
    }
}
