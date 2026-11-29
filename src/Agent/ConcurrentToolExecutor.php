<?php

declare(strict_types=1);

namespace Strands\Agent;

use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\Pipeline\Queue;
use Generator;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Runtime\CancellationBridge;
use Strands\Runtime\CancellationScope;
use Strands\Runtime\TaskPool;
use Strands\Telemetry\CurrentContext;

/** Run sibling tools in cooperative fibers while streaming events as they arrive. */
final class ConcurrentToolExecutor implements ToolExecutor
{
    /**
     * @param list<ToolUseBlock> $toolUses
     * @param list<ToolResultBlock> $initialResults
     * @param callable(ToolUseBlock, int, list<ToolResultBlock>): Generator<int, object, mixed, ToolResultBlock|AgentResult> $execute
     * @return Generator<int, object, mixed, list<ToolResultBlock>|AgentResult>
     */
    public function execute(
        array $toolUses,
        array $initialResults,
        callable $execute,
        ?CancellationSignal $signal = null,
    ): Generator {
        if (count($toolUses) <= 1) {
            return yield from new SequentialToolExecutor()->execute($toolUses, $initialResults, $execute);
        }

        $remaining = count($toolUses);
        $pool = new TaskPool($remaining, 0);
        /** @var Queue<object> $events */
        $events = new Queue();
        $iterator = $events->iterate();
        $trace = CurrentContext::current();
        $bridge = $signal === null ? null : new CancellationBridge($signal);
        $inheritedCancellation = CancellationScope::current();
        $abort = new DeferredCancellation();
        $cancellation = new CompositeCancellation(...array_filter([
            $abort->getCancellation(), $bridge?->cancellation(), $inheritedCancellation,
        ]));

        $results = [];
        try {
            foreach ($toolUses as $index => $toolUse) {
                $pool->spawn(static function () use (
                    $index,
                    $toolUse,
                    $initialResults,
                    $execute,
                    $trace,
                    $cancellation,
                    $events,
                    $abort,
                    &$remaining,
                    &$results,
                ): void {
                    try {
                        $abort->getCancellation()->throwIfRequested();
                        $results[$index] = CurrentContext::run($trace, static fn (): ToolResultBlock|AgentResult => CancellationScope::run(
                            $cancellation,
                            static function () use ($execute, $toolUse, $index, $initialResults, $events, $abort): ToolResultBlock|AgentResult {
                                $stream = $execute($toolUse, $index, $initialResults);
                                foreach ($stream as $event) {
                                    $abort->getCancellation()->throwIfRequested();
                                    $events->push($event);
                                }

                                return $stream->getReturn();
                            },
                        ));
                    } catch (\Throwable $error) {
                        if (!$abort->isCancelled() && !$events->isDisposed()) {
                            $abort->cancel($error);
                            $events->error($error);
                        }
                    } finally {
                        if (--$remaining === 0 && !$events->isComplete() && !$events->isDisposed()) {
                            $events->complete();
                        }
                    }
                });
            }

            while ($iterator->continue()) {
                yield $iterator->getValue();
            }
            ksort($results);
            foreach ($results as $result) {
                if ($result instanceof AgentResult) {
                    return $result;
                }
                $initialResults[] = $result;
            }

            return $initialResults;
        } finally {
            $abort->cancel();
            $iterator->dispose();
            $bridge?->close();
            $pool->close();
        }
    }
}
