<?php

declare(strict_types=1);

namespace Strands\BackgroundTasks;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use Closure;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\ContentBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Runtime\TaskPool;

use function Amp\Future\awaitFirst;

/** Runs tasks cooperatively, holding a physical execution slot until each callback returns. */
final class InProcessTaskManager
{
    /** @var array<string, TaskRecord> */
    private array $records = [];

    /** @var array<string, BackgroundTask> */
    private array $restored = [];

    /** @var Closure(): void|null */
    private readonly ?Closure $onUpdated;
    private readonly TaskPool $pool;

    /** @param null|callable(): void $onUpdated */
    public function __construct(
        int $maxConcurrency = 4,
        private readonly ?float $timeoutSeconds = null,
        ?callable $onUpdated = null,
    ) {
        if ($timeoutSeconds !== null && (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0)) {
            throw new \InvalidArgumentException('Background task timeout must be finite and positive.');
        }
        $this->pool = new TaskPool($maxConcurrency, PHP_INT_MAX - max(1, $maxConcurrency));
        $this->onUpdated = $onUpdated === null ? null : Closure::fromCallable($onUpdated);
    }

    /** @param callable(TaskExecution): ToolResultBlock $execute */
    public function submit(
        ToolUseBlock $use,
        StateStore $state,
        callable $execute,
        ?InvocationContext $invocationContext = null,
    ): BackgroundTask {
        $id = 'bg-' . bin2hex(random_bytes(12));
        $record = new TaskRecord($id, self::now(), $use, $state, $invocationContext, Closure::fromCallable($execute));
        $this->records[$id] = $record;
        $this->changed();
        $this->schedule($record);

        return $record->task;
    }

    public function get(string $id): BackgroundTask
    {
        return $this->records[$id]->task ?? $this->restored[$id]
            ?? throw new \OutOfBoundsException('Unknown background task ' . $id . '.');
    }

    /** @return list<BackgroundTask> */
    public function list(): array
    {
        return [...array_values($this->restored), ...array_map(static fn (TaskRecord $record): BackgroundTask =>
            $record->task, array_values($this->records))];
    }

    public function wait(string $id, ?Cancellation $cancellation = null): BackgroundTask
    {
        $task = $this->get($id);
        $record = $this->records[$id] ?? null;

        return $record === null || $task->status->isTerminal() || $task->status === TaskStatus::InputRequired
            ? $task : $record->settled->getFuture()->await($cancellation);
    }

    public function waitForNextSettlement(?Cancellation $cancellation = null): void
    {
        $running = [];
        foreach ($this->records as $record) {
            if ($record->task->status === TaskStatus::Queued || $record->task->status === TaskStatus::Working) {
                $running[] = $record->settled->getFuture();
            }
        }
        if ($running !== []) {
            awaitFirst($running, $cancellation);
        }
    }

    /** @param array<string, mixed> $responses */
    public function resume(string $id, array $responses): BackgroundTask
    {
        $task = $this->get($id);
        $record = $this->records[$id] ?? null;
        if ($record === null || $task->status !== TaskStatus::InputRequired) {
            throw new \LogicException('Background task is not waiting for interrupt responses.');
        }
        $prefix = $record->prefix();
        $local = [];
        foreach ($responses as $key => $value) {
            if (!str_starts_with($key, $prefix)) {
                throw new \InvalidArgumentException('The interrupt does not belong to this background task.');
            }
            $local[substr($key, strlen($prefix))] = $value;
        }
        $record->interruptState->resume($local);
        $record->settled = new DeferredFuture();
        $this->transition($record, TaskStatus::Queued);
        $this->schedule($record);

        return $record->task;
    }

    public function cancel(string $id): BackgroundTask
    {
        $task = $this->get($id);
        $record = $this->records[$id] ?? null;
        if ($record !== null && !$task->status->isTerminal()) {
            $this->transition($record, TaskStatus::Cancelled);
            $record->cancellation->cancel();
            return $record->task;
        }

        return $task;
    }

    public function cancelAll(): void
    {
        foreach (array_keys($this->records) as $id) {
            $this->cancel($id);
        }
    }

    /** @param list<string> $ids */
    public function remove(array $ids): void
    {
        foreach ($ids as $id) {
            if (!$this->get($id)->status->isTerminal()) {
                throw new \LogicException('An active background task cannot be removed.');
            }
        }
        foreach ($ids as $id) {
            unset($this->records[$id], $this->restored[$id]);
        }
        $this->changed();
    }

    public function hasLiveTasks(): bool
    {
        return $this->pool->count() > 0 || array_any($this->records, static fn (TaskRecord $record): bool =>
            !$record->task->status->isTerminal());
    }

    /** @param list<BackgroundTask> $tasks */
    public function restore(array $tasks): void
    {
        if ($this->hasLiveTasks()) {
            throw new \LogicException('Settle the active background tasks before restoring state.');
        }
        $this->records = [];
        $this->restored = [];
        foreach ($tasks as $task) {
            $this->restored[$task->id] = $task->status->isTerminal() ? $task : new BackgroundTask(
                $task->id,
                $task->toolUseId,
                $task->toolName,
                TaskStatus::Failed,
                $task->createdAt,
                self::now(),
                error: ['type' => 'execution_error', 'message' => 'The background execution was lost when the process stopped.'],
            );
        }
        $this->changed();
    }

    public function close(): void
    {
        $this->cancelAll();
        $this->pool->close();
    }

    private function schedule(TaskRecord $record): void
    {
        try {
            $this->pool->spawn(fn (Cancellation $cancellation) => $this->run($record, $cancellation));
        } catch (\Throwable $error) {
            $this->failure($record, 'execution_error', $error->getMessage());
        }
    }

    private function run(TaskRecord $record, Cancellation $pool): void
    {
        if ($record->task->status !== TaskStatus::Queued) {
            return;
        }
        $own = $record->cancellation->getCancellation();
        $deadline = $this->timeoutSeconds === null ? null : new TimeoutCancellation($this->timeoutSeconds);
        $cancellation = $deadline === null ? new CompositeCancellation($pool, $own) : new CompositeCancellation($pool, $own, $deadline);
        $this->transition($record, TaskStatus::Working);
        $timer = $deadline?->subscribe(function () use ($record): void {
            if ($record->task->status === TaskStatus::Working) {
                $this->failure($record, 'timeout', 'Background task timed out.');
            }
        });

        try {
            $result = ($record->execute)(new TaskExecution(
                $record->toolUse,
                $record->invocationState,
                $record->interruptState,
                $cancellation,
                $record->invocationContext,
            ));
            $cancellation->throwIfRequested();
            if ($record->task->status !== TaskStatus::Working) {
                return;
            }
            if ($result->status === 'success') {
                $this->transition($record, TaskStatus::Completed, $result->content);
            } elseif (self::isAbort($result->error)) {
                $this->transition($record, TaskStatus::Cancelled);
            } else {
                $text = $result->content[0] ?? null;
                $message = $result->error?->getMessage() ?? ($text instanceof TextBlock ? $text->text : 'Background tool returned an error.');
                $this->failure($record, 'tool_error', $message, $result->content);
            }
        } catch (InterruptException $error) {
            if ($record->task->status === TaskStatus::Working) {
                $record->interruptState->activate($error->interrupts, preserveResponses: true);
                $interrupts = array_map(static fn (Interrupt $interrupt): Interrupt => new Interrupt(
                    $record->prefix() . $interrupt->id,
                    $interrupt->name,
                    $interrupt->reason,
                ), $record->interruptState->unanswered());
                $this->transition($record, TaskStatus::InputRequired, interrupts: $interrupts);
            }
        } catch (CancelledException $error) {
            if ($record->task->status === TaskStatus::Working) {
                if ($deadline?->isRequested() === true) {
                    $this->failure($record, 'timeout', 'Background task timed out.');
                } elseif ($cancellation->isRequested() || self::isAbort($error)) {
                    $this->transition($record, TaskStatus::Cancelled);
                } else {
                    $this->failure($record, 'execution_error', $error->getMessage());
                }
            }
        } catch (\Throwable $error) {
            if ($record->task->status === TaskStatus::Working) {
                $this->failure($record, 'execution_error', $error->getMessage());
            }
        } finally {
            if ($timer !== null) {
                $deadline->unsubscribe($timer);
            }
        }
    }

    private static function isAbort(?\Throwable $error): bool
    {
        return $error instanceof CancelledException && !($error->getPrevious() instanceof TimeoutException);
    }

    /**
     * @param 'tool_error'|'execution_error'|'timeout' $type
     * @param list<ContentBlock>|null $content
     */
    private function failure(TaskRecord $record, string $type, string $message, ?array $content = null): void
    {
        $this->transition($record, TaskStatus::Failed, $content, ['type' => $type, 'message' => $message]);
    }

    /**
     * @param list<ContentBlock>|null $content
     * @param array{type: 'tool_error'|'execution_error'|'timeout', message: string}|null $failure
     * @param list<Interrupt> $interrupts
     */
    private function transition(
        TaskRecord $record,
        TaskStatus $status,
        ?array $content = null,
        ?array $failure = null,
        array $interrupts = [],
    ): void {
        $previous = $record->task;
        $record->task = new BackgroundTask(
            $previous->id,
            $previous->toolUseId,
            $previous->toolName,
            $status,
            $previous->createdAt,
            self::now(),
            $content,
            $failure,
            $interrupts,
        );
        if ($status->isTerminal() || $status === TaskStatus::InputRequired) {
            if (!$record->settled->isComplete()) {
                $record->settled->complete($record->task);
            }
        }
        $this->changed();
    }

    private function changed(): void
    {
        if ($this->onUpdated !== null) {
            ($this->onUpdated)();
        }
    }

    private static function now(): string
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
