<?php

declare(strict_types=1);

namespace Strands\Runtime;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Future;
use Closure;
use LogicException;
use Throwable;

/** Structured, fail-fast cooperative scope adapted from Python bidi/_async/_task_group.py. @internal */
final class TaskGroup
{
    private ?TaskPool $pool = null;

    public function __construct(private readonly int $concurrency = 16, private readonly int $pendingCapacity = 64)
    {
    }

    /**
     * The body and children must pass the supplied cancellation to suspending operations.
     * @template T
     * @param Closure(self, Cancellation): T $body
     * @return T
     */
    public function run(Closure $body, ?Cancellation $parent = null): mixed
    {
        if ($this->pool !== null) {
            throw new LogicException('The task group is already running.');
        }
        $parent?->throwIfRequested();
        $pool = $this->pool = new TaskPool($this->concurrency, $this->pendingCapacity, $parent, true);
        $failure = null;
        $cancelledByChild = false;
        try {
            $result = $body($this, $pool->cancellation());
            $pool->join();

            return $result;
        } catch (Throwable $error) {
            $failure = $error;
            $cancelledByChild = $error instanceof CancelledException && $pool->isFailed() && !$parent?->isRequested();
            throw $error;
        } finally {
            try {
                $pool->close();
            } catch (Throwable $error) {
                if ($failure === null || $cancelledByChild) {
                    throw $error;
                }
                AggregateException::throwIfAny([$failure, $error]);
            } finally {
                $this->pool = null;
            }
        }
    }

    /**
     * @template T
     * @param Closure(Cancellation): T $callback
     * @return Future<T>
     */
    public function spawn(Closure $callback): Future
    {
        if ($this->pool === null) {
            throw new LogicException('Tasks can only be spawned inside run().');
        }
        return $this->pool->spawn($callback);
    }
}
