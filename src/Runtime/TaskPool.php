<?php

declare(strict_types=1);

namespace Strands\Runtime;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\Future;
use Amp\NullCancellation;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Pipeline\Queue;
use Closure;
use Countable;
use Fiber;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use Throwable;

use function Amp\async;

/**
 * Bounded cooperative task ownership. No event-loop run(), blocking-call offloading, or forced fiber interruption.
 * Failures seal admission and are retained until join/close, even if the caller drops the returned Future.
 * Unlike Python's reusable cancel(), close/cancel is terminal; construct a new pool for a new lifecycle.
 * @internal
 */
final class TaskPool implements Countable
{
    /** @var array<int, Future<mixed>> */
    private array $tasks = [];

    /** @var array<int, true> */
    private array $taskFibers = [];

    /** @var list<Throwable> */
    private array $errors = [];

    /** @var Queue<bool> */
    private readonly Queue $permits;

    /** @var ConcurrentIterator<bool> */
    private readonly ConcurrentIterator $available;

    private readonly DeferredCancellation $source;
    private readonly Cancellation $parent;
    private readonly Cancellation $cancellation;
    private int $nextId = 0;
    private bool $accepting = true;
    private bool $closed = false;
    private bool $joining = false;

    public function __construct(
        private readonly int $concurrency = 16,
        private readonly int $pendingCapacity = 64,
        ?Cancellation $parent = null,
        private readonly bool $cancelOnFailure = false,
    ) {
        if ($concurrency < 1 || $pendingCapacity < 0 || $pendingCapacity > PHP_INT_MAX - $concurrency) {
            throw new InvalidArgumentException('Concurrency must be positive and pending capacity nonnegative, without overflow.');
        }
        $this->parent = $parent ?? new NullCancellation();
        $this->source = new DeferredCancellation();
        $this->cancellation = new CompositeCancellation($this->parent, $this->source->getCancellation());
        $this->permits = new Queue($concurrency);
        $this->available = $this->permits->iterate();
        for ($i = 0; $i < $concurrency; ++$i) {
            $this->permits->push(true);
        }
    }

    public function cancellation(): Cancellation
    {
        return $this->cancellation;
    }

    public function isFailed(): bool
    {
        return $this->errors !== [];
    }

    public function count(): int
    {
        return count($this->tasks);
    }

    /**
     * @template T
     * @param Closure(Cancellation): T $callback
     * @return Future<T>
     */
    public function spawn(Closure $callback): Future
    {
        if (!$this->accepting) {
            throw new LogicException('The task pool is closed or has failed.');
        }
        $this->cancellation->throwIfRequested();
        if (count($this->tasks) >= $this->concurrency + $this->pendingCapacity) {
            throw new OverflowException('The task pool admission capacity is exhausted.');
        }
        $id = $this->nextId++;
        $future = async(function () use ($id, $callback): mixed {
            $fiber = Fiber::getCurrent();
            assert($fiber !== null);
            $fiberId = spl_object_id($fiber);
            $this->taskFibers[$fiberId] = true;
            $acquired = false;
            try {
                $this->cancellation->throwIfRequested();
                $acquired = $this->available->continue($this->cancellation);
                $this->cancellation->throwIfRequested();
                return $callback($this->cancellation);
            } catch (CancelledException $error) {
                // A child's cancellation alone is not a group failure (matching asyncio.TaskGroup).
                throw $error;
            } catch (Throwable $error) {
                $this->errors[] = $error;
                $this->accepting = false;
                if ($this->cancelOnFailure) {
                    $this->source->cancel($error);
                }
                throw $error;
            } finally {
                if ($acquired) {
                    // Each acquisition returns exactly one permit: this bounded push cannot wait.
                    $this->permits->push(true);
                }
                unset($this->tasks[$id], $this->taskFibers[$fiberId]);
            }
        });
        $this->tasks[$id] = $future;
        $future->ignore();
        return $future;
    }

    /** Wait for all admitted work. Caller cancellation cancels the pool, then joins without cancelling cleanup. */
    public function join(?Cancellation $caller = null): void
    {
        $this->assertCanJoin();
        $this->joining = true;
        $abort = null;
        try {
            try {
                $caller?->throwIfRequested();
            } catch (CancelledException $error) {
                $abort = $error;
                $this->accepting = false;
                $this->source->cancel($error);
            }
            while ($this->tasks !== []) {
                foreach ($this->tasks as $task) {
                    try {
                        $task->await($abort === null ? $caller : null);
                    } catch (CancelledException $error) {
                        if ($abort === null && $caller?->isRequested()) {
                            $abort = $error;
                            $this->accepting = false;
                            $this->source->cancel($error);
                        }
                    } catch (Throwable) {
                        // The task wrapper retains the original failure, including failures during finally blocks.
                    }
                }
            }
            $errors = $this->errors;
            $this->errors = [];
            if ($abort !== null) {
                $errors[] = $abort;
            }
            try {
                $this->parent->throwIfRequested();
            } catch (CancelledException $error) {
                $errors[] = $error;
            }
            AggregateException::throwIfAny($errors);
        } finally {
            $this->joining = false;
        }
    }

    public function cancel(): void
    {
        $this->close();
    }

    /** Terminal and idempotent. Cancellation is cooperative; cleanup must itself eventually finish. */
    public function close(): void
    {
        $this->assertCanJoin();
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->accepting = false;
        $this->source->cancel();
        try {
            $this->join();
        } finally {
            $this->available->dispose();
        }
    }

    private function assertCanJoin(): void
    {
        $fiber = Fiber::getCurrent();
        if ($this->joining || ($fiber !== null && isset($this->taskFibers[spl_object_id($fiber)]))) {
            throw new LogicException('A task cannot join its own pool, and concurrent joins are not supported.');
        }
    }
}
