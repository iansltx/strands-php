<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\Pipeline\DisposedException;
use Amp\Pipeline\Queue;
use Closure;
use Generator;
use Strands\Agent\AgentResult;
use Strands\Agent\CancellationSignal;
use Strands\Runtime\AmpCancellationSignal;
use Strands\Runtime\CancellationScope;
use Strands\Runtime\ExecutionDeadline;
use Strands\Runtime\TaskPool;
use Strands\Telemetry\CurrentContext;

/** @internal Owns a batch of independently progressing child streams. */
final class GraphBatch
{
    /**
     * @param array<string, Closure(CancellationSignal): Generator<int, object, mixed, AgentResult|MultiAgentRunResult>> $nodes
     * @return Generator<string, object>
     */
    public static function stream(array $nodes, ?float $nodeTimeout, Cancellation $abort): Generator
    {
        if ($nodes === []) {
            return;
        }
        /** @var Queue<array{string, object}> $queue */
        $queue = new Queue(0);
        $iterator = $queue->iterate();
        $remaining = count($nodes);
        $pool = new TaskPool($remaining, 0);
        $trace = CurrentContext::current();
        try {
            foreach ($nodes as $nodeId => $node) {
                $pool->spawn(static function (Cancellation $scope) use ($node, $nodeId, $queue, $nodeTimeout, $abort, $trace, &$remaining): void {
                    try {
                        $run = new CompositeCancellation($scope, $abort);
                        $result = CurrentContext::run($trace, static fn (): GraphNodeExecution => self::execute($node, $nodeTimeout, $run, static function (object $event) use ($queue, $nodeId): void {
                            $queue->push([$nodeId, $event]);
                        }));
                        if (!$run->isRequested()) {
                            $queue->push([$nodeId, $result]);
                        }
                    } catch (DisposedException $error) {
                        if (!$queue->isDisposed()) {
                            throw $error;
                        }
                    } finally {
                        if (--$remaining === 0 && !$queue->isDisposed()) {
                            $queue->complete();
                        }
                    }
                });
            }
            while ($iterator->continue($abort)) {
                [$nodeId, $event] = $iterator->getValue();
                yield $nodeId => $event;
            }
            $abort->throwIfRequested();
        } finally {
            $iterator->dispose();
            $pool->close();
        }
    }

    /**
     * @param Closure(CancellationSignal): Generator<int, object, mixed, AgentResult|MultiAgentRunResult> $node
     * @param Closure(object): void $publish
     */
    private static function execute(Closure $node, ?float $nodeTimeout, Cancellation $run, Closure $publish): GraphNodeExecution
    {
        $start = hrtime(true);
        $deadline = $nodeTimeout === null ? null : new ExecutionDeadline($nodeTimeout);
        $cancel = $deadline === null ? $run : new CompositeCancellation($run, $deadline->cancellation());
        $result = null;
        $error = null;
        try {
            $result = CancellationScope::run($cancel, static function () use ($node, $publish, $cancel): AgentResult|MultiAgentRunResult|null {
                $stream = $node(new AmpCancellationSignal($cancel));
                foreach ($stream as $event) {
                    if ($cancel->isRequested()) {
                        return null;
                    }
                    $publish($event);
                }

                return $stream->getReturn();
            });
        } catch (\Throwable $caught) {
            $error = $caught;
        } finally {
            $deadline?->close();
        }

        $seconds = (hrtime(true) - $start) / 1_000_000_000;

        return new GraphNodeExecution($result, $seconds, $nodeTimeout !== null && $seconds >= $nodeTimeout, $error);
    }
}
