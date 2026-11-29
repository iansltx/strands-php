<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\NullCancellation;
use Generator;
use Strands\Agent\Agent;
use Strands\Agent\CancellationSignal;
use Strands\Agent\InvocationContext;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Snapshot;
use Strands\Messages\ContentBlock;
use Strands\Messages\TextBlock;
use Strands\Models\Metrics;
use Strands\Models\Usage;
use Strands\Runtime\CancellationBridge;
use Strands\Runtime\ExecutionDeadline;
use Strands\Session\SnapshotSessionManager;
use Strands\Support\Json;
use Strands\Telemetry\CurrentContext;

final readonly class Graph implements MultiAgentOrchestrator
{
    /** @var array<string, Agent|MultiAgentOrchestrator> */
    private array $nodes;

    /** @var list<GraphEdge> */
    private array $edges;

    /** @var array<string, Snapshot|null> */
    private array $nodeSnapshots;

    private MultiAgentHookRegistry $hooks;

    private ?float $nodeTimeout;

    private ?float $overallTimeout;

    private bool $resetOnRevisit;

    private SharedContext $initialSharedContext;

    private SharedContext $seedSharedContext;

    private RestoredMultiAgentState $restoredState;

    private LatestRunState $latestRunState;

    /** @var \ArrayObject<int, string|ContentBlock|list<ContentBlock|array<string, mixed>>> */
    private \ArrayObject $currentTask;

    /** @var \ArrayObject<string, MultiAgentStatus> */
    private \ArrayObject $nodeStatuses;

    /** @var list<string> */
    private array $entryNodeIds;

    /**
     * @param array<string, Agent|MultiAgentOrchestrator> $nodes
     * @param list<GraphEdge> $edges
     * @param list<string> $entryNodeIds
     * @phpstan-param list<string> $entryNodeIds
     * @param array<string, bool|int|float|string|null> $traceAttributes
     */
    public function __construct(
        array $nodes,
        array $edges,
        public string $startNodeId,
        public int $maxSteps = 50,
        private string $graphId = "graph",
        private string $graphName = "Graph",
        private ?string $graphDescription = null,
        ?float $nodeTimeout = null,
        ?float $overallTimeout = null,
        ?float $executionTimeout = null,
        bool $resetOnRevisit = false,
        ?SharedContext $sharedContext = null,
        array $entryNodeIds = [],
        private readonly ?SnapshotSessionManager $sessionManager = null,
        private array $traceAttributes = [],
    ) {
        if ($nodes === []) {
            throw new \InvalidArgumentException(
                "Graph requires at least one node.",
            );
        }

        if ($startNodeId === "") {
            throw new \InvalidArgumentException(
                "Graph start node id must be a non-empty string.",
            );
        }

        if ($this->graphId === "") {
            throw new \InvalidArgumentException(
                "Graph id must be a non-empty string.",
            );
        }

        if ($this->graphName === "") {
            throw new \InvalidArgumentException(
                "Graph name must be a non-empty string.",
            );
        }

        if ($maxSteps < 1) {
            throw new \InvalidArgumentException(
                "Graph max steps must be greater than zero.",
            );
        }

        $overallTimeout ??= $executionTimeout;
        $this->assertTimeout($nodeTimeout, "Graph node timeout");
        $this->assertTimeout($overallTimeout, "Graph overall timeout");

        $normalizedNodes = [];
        $executors = [];
        foreach ($nodes as $id => $agent) {
            if ($id === "") {
                throw new \InvalidArgumentException(
                    "Graph node ids must be non-empty strings.",
                );
            }

            if (
                !$agent instanceof Agent &&
                !$agent instanceof MultiAgentOrchestrator
            ) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Graph node "%s" must be an Agent or MultiAgentOrchestrator.',
                        $id,
                    ),
                );
            }

            $identity = spl_object_id($agent);
            if (isset($executors[$identity])) {
                throw new \InvalidArgumentException('Each graph node must use a distinct executor instance.');
            }
            $executors[$identity] = true;
            $normalizedNodes[$id] = $agent;
        }

        if (!isset($normalizedNodes[$startNodeId])) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Graph start node "%s" is not registered.',
                    $startNodeId,
                ),
            );
        }

        foreach ($edges as $edge) {
            if (!isset($normalizedNodes[$edge->from])) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Graph edge source "%s" is not registered.',
                        $edge->from,
                    ),
                );
            }

            if (!isset($normalizedNodes[$edge->to])) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Graph edge target "%s" is not registered.',
                        $edge->to,
                    ),
                );
            }
        }

        $normalizedEntries = [];
        foreach ($entryNodeIds as $entryNodeId) {
            if (!isset($normalizedNodes[$entryNodeId])) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Graph entry point "%s" is not registered.',
                        $entryNodeId,
                    ),
                );
            }

            if (!in_array($entryNodeId, $normalizedEntries, true)) {
                $normalizedEntries[] = $entryNodeId;
            }
        }

        $snapshots = [];
        foreach ($normalizedNodes as $id => $executor) {
            $snapshots[$id] = ExecutionSupport::snapshot($executor);
        }

        $this->nodes = $normalizedNodes;
        $this->edges = array_values($edges);
        $this->nodeSnapshots = $snapshots;
        $this->hooks = new MultiAgentHookRegistry();
        $this->nodeTimeout = $nodeTimeout;
        $this->overallTimeout = $overallTimeout;
        $this->resetOnRevisit = $resetOnRevisit;
        $this->initialSharedContext =
            $sharedContext?->copy() ?? new SharedContext();
        $this->seedSharedContext = $this->initialSharedContext->copy();
        $this->restoredState = new RestoredMultiAgentState();
        $this->latestRunState = new LatestRunState();
        /** @var \ArrayObject<int, string|ContentBlock|list<ContentBlock|array<string, mixed>>> $currentTask */
        $currentTask = new \ArrayObject();
        $this->currentTask = $currentTask;
        /** @var \ArrayObject<string, MultiAgentStatus> $nodeStatuses */
        $nodeStatuses = new \ArrayObject();
        $this->nodeStatuses = $nodeStatuses;
        $this->entryNodeIds = in_array(
            $startNodeId,
            $normalizedEntries,
            true,
        )
            ? $normalizedEntries
            : [$startNodeId, ...$normalizedEntries];

        // The snapshot session manager wires its hooks at this init point, mirroring
        // upstream's MultiAgentInitializedEvent registration on the graph's hook registry.
        if ($this->sessionManager !== null) {
            $this->hooks->addPlugin($this->sessionManager, $this);
        }
    }

    public function id(): string
    {
        return $this->graphId;
    }

    public function name(): string
    {
        return $this->graphName;
    }

    public function description(): ?string
    {
        return $this->graphDescription;
    }

    /** @return array<string, Agent|MultiAgentOrchestrator> */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /** @return list<GraphEdge> */
    public function edges(): array
    {
        return $this->edges;
    }

    /** @return list<string> */
    public function entryNodeIds(): array
    {
        return $this->entryNodeIds;
    }

    public function sharedContext(): SharedContext
    {
        return $this->initialSharedContext->copy();
    }

    /**
     * @param callable(MultiAgentEvent): mixed $callback
     * @return callable(): void
     */
    public function addHook(string $eventType, callable $callback): callable
    {
        return $this->hooks->add($eventType, $callback);
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function run(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): GraphRunResult {
        $stream = $this->stream($input, $options);
        foreach ($stream as $_event) {
        }

        $result = $stream->getReturn();
        if (!$result instanceof GraphRunResult) {
            throw new \RuntimeException(
                "Graph invocation completed without producing a result.",
            );
        }

        return $result;
    }

    /**
     * Execute the graph as a DAG.
     *
     * Nodes are scheduled in batches: every node whose incoming edges are satisfied
     * runs in the current batch, then the newly satisfied nodes form the next batch.
     * A node may therefore fan out to several successors and fan in from several
     * predecessors, with all satisfied dependency results joined into its input.
     *
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, GraphRunResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        return yield from CurrentContext::isolateStream(MultiAgentTelemetry::stream(
            'invoke_graph',
            $input,
            $this->traceAttributes,
            $this->streamInvocation($input, $options),
        ));
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, GraphRunResult>
     */
    private function streamInvocation(string|ContentBlock|array $input, ?InvokeOptions $options): Generator
    {
        $responses = ExecutionSupport::interruptResponses($input);
        $invocationState =
            ExecutionSupport::mergeInvocationState($options, []);

        // Lifecycle hooks run before the run consumes restored state, mirroring upstream
        // `5d5ffd2b`: the before-invocation event is dispatched before the orchestrator reads
        // its in-memory state, so a snapshot session manager restores the persisted state
        // lazily on this first invocation and the resume machinery applies it (together with
        // the caller's interrupt response) instead of starting from scratch.
        yield $this->event("multiAgentBeforeInvocation", [
            "type" => "graph",
            "id" => $this->graphId,
            "input" => $responses === null ? ExecutionSupport::inputToText($input) : '',
            "restored" => $this->restoredState->payload() !== null,
            "invocationState" => $invocationState,
        ]);

        $restored = $this->restoredState->payload();
        if ($responses !== null) {
            $restored ??= $this->serializeState();
            ExecutionSupport::restoreInterruptedExecutors($this->nodes, $restored, $responses);
        }
        $this->restoredState->clear();
        $savedContext = $restored['invocationContext'] ?? null;
        $options = ExecutionSupport::sharedRequestOptions(
            $options,
            is_array($savedContext) ? InvocationContext::restoreState($savedContext) : null,
        );
        if ($restored === null) {
            $this->latestRunState->clear();
            $this->nodeStatuses->exchangeArray([]);
        }
        $history = $this->restoredGraphHistory($restored);
        $shared =
            $this->restoredSharedContext($restored) ??
            $this->initialSharedContext->copy();
        /** @var string|ContentBlock|list<ContentBlock|array<string, mixed>> $task */
        $task = $this->restoredCurrentInput($restored, $input, $responses !== null);
        $this->currentTask->offsetSet(0, $task);

        $results = $this->indexResults($history);
        $completed = $this->indexStatus($history, MultiAgentStatus::Completed);
        $failed = $this->indexStatus($history, MultiAgentStatus::Failed);
        $visited = $completed;

        // Nodes interrupted in the restored state re-run with the caller's response as
        // their input, mirroring upstream `resume(task)` applying the interrupt response
        // after the state restore.
        $resumedInterrupted =
            $restored !== null &&
            $this->statusFromPayload($restored) === MultiAgentStatus::Interrupted
                ? $this->indexStatus($history, MultiAgentStatus::Interrupted)
                : [];

        $accumulatedUsage = $this->restoredUsage($restored);
        $accumulatedMetrics = $this->restoredMetrics($restored);
        $executionCount = $this->restoredExecutionCount($restored);
        $committedExecutionTime = $this->restoredExecutionTime($restored);

        $startedAt = microtime(true);
        $deadline = $this->overallTimeout === null ? null : new ExecutionDeadline($this->overallTimeout);
        $caller = $options->cancellationSignal === null ? null : new CancellationBridge($options->cancellationSignal);
        $abort = new CompositeCancellation(
            $deadline?->cancellation() ?? new NullCancellation(),
            $caller?->cancellation() ?? new NullCancellation(),
        );

        if ($history !== []) {
            $this->latestRunState->record(
                $this->buildResult(
                    invocationContext: $options->invocationContext,
                    history: $history,
                    status: MultiAgentStatus::Executing,
                    shared: $shared,
                    accumulatedUsage: $accumulatedUsage,
                    accumulatedMetrics: $accumulatedMetrics,
                    executionCount: $executionCount,
                    executionTimeMs: $committedExecutionTime,
                ),
                $invocationState,
            );
        }

        $readyNodeIds = $this->initialReadyNodeIds($restored, $history);
        if ($responses !== null) {
            $history = array_values(array_filter($history, static fn (GraphNodeResult $node): bool =>
                $node->status() !== MultiAgentStatus::Interrupted));
        }
        $step = count($history);

        while ($readyNodeIds !== []) {
            $reason = $this->cancellationReason($abort, $options->cancellationSignal, $startedAt);
            if ($reason !== null) {
                $cancelled = $options->cancellationSignal?->isCancelled() ?? false;
                if ($history === []) {
                    $history[] = $this->failedNode($readyNodeIds[0], $reason);
                }

                $result = $this->buildResult(
                    invocationContext: $options->invocationContext,
                    history: $history,
                    status: MultiAgentStatus::Failed,
                    reason: $reason,
                    shared: $shared,
                    accumulatedUsage: $accumulatedUsage,
                    accumulatedMetrics: $accumulatedMetrics,
                    executionCount: $executionCount,
                    executionTimeMs: $committedExecutionTime +
                        $this->elapsedMilliseconds($startedAt),
                );

                yield $this->event($cancelled ? 'multiAgentCancelled' : 'multiAgentTimeout', [
                    "scope" => "overall",
                    "reason" => $reason,
                ]);

                return yield from $this->finalize($result);
            }

            if ($step >= $this->maxSteps) {
                return yield from $this->finalize($this->buildResult(
                    invocationContext: $options->invocationContext,
                    history: $history,
                    status: MultiAgentStatus::Failed,
                    reason: sprintf('Graph exceeded max steps (%d).', $this->maxSteps),
                    shared: $shared,
                    accumulatedUsage: $accumulatedUsage,
                    accumulatedMetrics: $accumulatedMetrics,
                    executionCount: $executionCount,
                    executionTimeMs: $committedExecutionTime + $this->elapsedMilliseconds($startedAt),
                ));
            }
            $limited = count($readyNodeIds) > $this->maxSteps - $step;
            $batch = array_slice($readyNodeIds, 0, $this->maxSteps - $step);
            $readyNodeIds = [];
            $timeoutReason = null;
            $batchError = null;
            $interrupted = false;
            $accountingBefore = [];
            $workers = [];

            // Publish the entire batch before any executor or snapshot hook can run.
            // Scheduling state is separate from results: dispatched nodes have no output yet.
            foreach ($batch as $nodeId) {
                $this->nodeStatuses->offsetSet($nodeId, MultiAgentStatus::Dispatched);
            }

            foreach ($batch as $nodeId) {
                if ($this->resetOnRevisit && isset($visited[$nodeId])) {
                    ExecutionSupport::restoreSnapshot(
                        $this->nodes[$nodeId],
                        $this->nodeSnapshots[$nodeId] ?? null,
                    );
                    unset($completed[$nodeId]);
                    unset($results[$nodeId]);
                    yield $this->event("multiAgentNodeReset", [
                        "nodeId" => $nodeId,
                    ]);
                }

                $this->nodeStatuses->offsetSet($nodeId, MultiAgentStatus::Executing);
                $visited[$nodeId] = true;
                $step++;
                $agent = $this->nodes[$nodeId];

                yield $this->event("multiAgentBeforeNode", [
                    "nodeId" => $nodeId,
                    "step" => $step,
                ]);
                yield $this->event("multiAgentNodeStart", [
                    "nodeId" => $nodeId,
                    "nodeType" => $this->executorType($agent),
                    "step" => $step,
                ]);

                $nodeInput = isset($resumedInterrupted[$nodeId])
                    ? $task
                    : $this->buildNodeInput(
                        $nodeId,
                        $task,
                        $results,
                        $completed,
                        $invocationState,
                    );

                $accountingBefore[$nodeId] = AccountingSnapshot::before($agent);
                $nodeResponses = isset($resumedInterrupted[$nodeId]) ? $responses : null;
                $workers[$nodeId] = static function (CancellationSignal $signal) use ($agent, $nodeInput, $options, $nodeResponses): Generator {
                    return yield from ExecutionSupport::stream($agent, $nodeInput, $options->withCancellationSignal($signal), $nodeResponses);
                };
            }

            $batchStream = NodeStreams::stream($workers, $this->nodeTimeout, $abort);
            try {
                foreach ($batchStream as $nodeId => $outcome) {
                    if (!$outcome instanceof NodeExecution) {
                        yield $this->event('multiAgentNodeStream', ['nodeId' => $nodeId, 'event' => $outcome]);
                        continue;
                    }
                    $agent = $this->nodes[$nodeId];
                    $elapsed = $outcome->seconds;
                    $execution = $outcome->result;
                    $error = $outcome->error;
                    if ($execution === null && $error === null && !$outcome->timedOut) {
                        $error = new \RuntimeException(sprintf('Graph node "%s" ended without a result.', $nodeId));
                    }
                    $reason = $outcome->timedOut ? $this->nodeTimeoutReason($nodeId) : $error?->getMessage();
                    $accounting = $execution === null ? new AccountingSnapshot() : AccountingSnapshot::fromResult($execution, $accountingBefore[$nodeId]);
                    $execution ??= ExecutionSupport::syntheticAgentResult($reason ?? '', MultiAgentStatus::Failed);
                    $status = $reason !== null ? MultiAgentStatus::Failed : ExecutionSupport::resultStatus($execution);
                    $nodeResult = new GraphNodeResult(
                        nodeId: $nodeId,
                        agent: $agent,
                        result: $execution,
                        status: $status,
                        executionTime: $execution instanceof MultiAgentAccounting
                            ? $execution->executionTime() : (int) round($elapsed * 1000),
                        accumulatedUsage: $accounting->usage,
                        accumulatedMetrics: $accounting->metrics,
                        executionCount: $accounting->executionCount,
                    );

                    $this->nodeStatuses->offsetSet($nodeId, $status);
                    $history[] = $nodeResult;
                    $results[$nodeId] = $nodeResult;
                    $shared->addContext($nodeId, 'output', $nodeResult->text());
                    $accumulatedUsage = ExecutionSupport::accumulateUsage($accumulatedUsage, $accounting->usage);
                    $accumulatedMetrics = ExecutionSupport::accumulateMetrics($accumulatedMetrics, $accounting->metrics);
                    $executionCount += $accounting->executionCount;

                    // Snapshot hooks see the committed result and the remaining in-flight nodes.
                    $this->latestRunState->record($this->buildResult(
                        invocationContext: $options->invocationContext,
                        history: $history,
                        status: MultiAgentStatus::Executing,
                        shared: $shared,
                        accumulatedUsage: $accumulatedUsage,
                        accumulatedMetrics: $accumulatedMetrics,
                        executionCount: $executionCount,
                        executionTimeMs: $committedExecutionTime + $this->elapsedMilliseconds($startedAt),
                    ), $invocationState);

                    yield $this->event('multiAgentNodeStop', [
                        'nodeId' => $nodeId, 'status' => $status->value, 'elapsedSeconds' => $elapsed,
                        'result' => $nodeResult, 'reason' => $reason,
                    ]);
                    yield $this->event('multiAgentAfterNode', ['nodeId' => $nodeId, 'status' => $status->value]);

                    if ($outcome->timedOut) {
                        $timeoutReason = $reason;
                        yield $this->event('multiAgentNodeTimeout', ['nodeId' => $nodeId, 'reason' => $reason]);
                        break;
                    }
                    if ($error !== null) {
                        $batchError = $error;
                        break;
                    }
                    if ($status === MultiAgentStatus::Interrupted) {
                        $interrupted = true;
                        yield $this->event('multiAgentNodeInterrupt', [
                            'nodeId' => $nodeId, 'interrupts' => ExecutionSupport::resultInterrupts($execution),
                        ]);
                    } elseif ($status === MultiAgentStatus::Failed) {
                        $failed[$nodeId] = true;
                    } else {
                        $completed[$nodeId] = true;
                    }
                }
            } catch (CancelledException $error) {
                if ($this->cancellationReason($abort, $options->cancellationSignal, $startedAt) === null) {
                    throw $error;
                }
            } finally {
                unset($batchStream);
            }

            $abortReason = $this->cancellationReason($abort, $options->cancellationSignal, $startedAt);
            if ($abortReason !== null && $batchError === null) {
                $cancelled = $options->cancellationSignal?->isCancelled() ?? false;
                $timeoutReason = $abortReason;
                if ($history === []) {
                    $history[] = $this->failedNode($batch[0], $timeoutReason);
                }
                yield $this->event($cancelled ? 'multiAgentCancelled' : 'multiAgentTimeout', ['scope' => 'overall', 'reason' => $timeoutReason]);
            }
            if ($timeoutReason !== null || $batchError !== null || $interrupted || $limited) {
                $reason = $timeoutReason ?? $batchError?->getMessage();
                $status = $reason === null && $interrupted ? MultiAgentStatus::Interrupted : MultiAgentStatus::Failed;
                if ($reason === null && !$interrupted) {
                    $reason = sprintf('Graph exceeded max steps (%d).', $this->maxSteps);
                }
                $result = $this->buildResult(
                    invocationContext: $options->invocationContext,
                    history: $history,
                    status: $status,
                    reason: $reason,
                    shared: $shared,
                    accumulatedUsage: $accumulatedUsage,
                    accumulatedMetrics: $accumulatedMetrics,
                    executionCount: $executionCount,
                    executionTimeMs: $committedExecutionTime +
                        $this->elapsedMilliseconds($startedAt),
                );

                return yield from $this->finalize($result, $batchError);
            }

            $newlyReady = $this->findNewlyReadyNodeIds(
                $batch,
                $results,
                $invocationState,
            );

            if ($newlyReady !== []) {
                yield $this->event("multiAgentHandoff", [
                    "fromNodeIds" => $batch,
                    "toNodeIds" => $newlyReady,
                    "from" => $batch[0],
                    "to" => $newlyReady[0],
                ]);
            }

            $readyNodeIds = $newlyReady;
        }

        $result = $this->buildResult(
            invocationContext: $options->invocationContext,
            history: $history,
            status: $failed === []
                ? MultiAgentStatus::Completed
                : MultiAgentStatus::Failed,
            shared: $shared,
            accumulatedUsage: $accumulatedUsage,
            accumulatedMetrics: $accumulatedMetrics,
            executionCount: $executionCount,
            executionTimeMs: $committedExecutionTime +
                $this->elapsedMilliseconds($startedAt),
        );

        return yield from $this->finalize($result);
    }

    /**
     * @param array<string, mixed> $invocationState
     * @return array<string, mixed>
     */
    public function serializeState(
        ?GraphRunResult $result = null,
        array $invocationState = [],
    ): array {
        $useLiveStatuses = $result === null;
        if ($result === null) {
            // Prefer the latest committed run state (mid- or post-run) over re-serializing
            // a restored payload, mirroring upstream reading its live GraphState.
            $live = $this->latestRunState->latest();
            if ($live instanceof GraphRunResult) {
                $result = $live;
                $invocationState = $invocationState !== []
                    ? $invocationState
                    : $this->latestRunState->invocationState();
            }
        }
        $restored = $result === null ? $this->restoredState->payload() : null;
        $history = $result?->nodeResults() ?? $this->restoredGraphHistory($restored);
        $nodeStatuses = array_map(
            static fn(GraphNodeResult $nodeResult): MultiAgentStatus => $nodeResult->status,
            $this->indexResults($history),
        );
        if ($useLiveStatuses) {
            $nodeStatuses = array_replace($nodeStatuses, $this->nodeStatuses->getArrayCopy());
        }
        $nodeResults =
            $result instanceof GraphRunResult
                ? array_map(
                    fn(
                        GraphNodeResult $nodeResult,
                    ): array => $this->serializeNodeResult($nodeResult),
                    $result->nodeResults(),
                )
                : $this->arrayList(
                    $restored["nodeResults"] ?? ($restored["results"] ?? []),
                );
        $path = $result?->path() ?? $this->stringList($restored["path"] ?? []);
        $status =
            $result?->status()->value ??
            (is_string($restored["status"] ?? null)
                ? $restored["status"]
                : ($nodeStatuses === [] ? MultiAgentStatus::Pending : MultiAgentStatus::Executing)->value);
        $shared =
            $result?->shared()->all() ??
            (is_array($restored["shared"] ?? null)
                ? $this->stringKeyed($restored["shared"])
                : $this->initialSharedContext->all());
        $currentNodeId =
            $this->stateString($restored, "currentNodeId", "current") ??
            ($status === MultiAgentStatus::Pending->value
                ? $this->entryNodeIds[0]
                : null);
        $readyNodeIds = $this->stringList(
            $restored["readyNodeIds"] ?? ($restored["ready"] ?? []),
        );
        if ($readyNodeIds === [] && $currentNodeId !== null) {
            $readyNodeIds = [$currentNodeId];
        }

        $completedNodeIds =
            $result instanceof GraphRunResult
                ? $result->completedNodeIds()
                : $this->stringList($restored["completedNodeIds"] ?? []);
        $failedNodeIds =
            $result instanceof GraphRunResult
                ? $result->failedNodeIds()
                : $this->stringList($restored["failedNodeIds"] ?? []);
        $interruptedNodeIds =
            $result instanceof GraphRunResult
                ? $result->interruptedNodeIds()
                : $this->stringList($restored["interruptedNodeIds"] ?? []);

        $nextNodesToExecute = [];
        if ($status !== MultiAgentStatus::Failed->value) {
            $nextNodesToExecute = $result instanceof GraphRunResult || ($restored === null && $nodeStatuses !== [])
                ? $this->computeReadyNodeIdsForResume(
                    $history,
                    $invocationState,
                    $nodeStatuses,
                )
                : $this->stringList($restored["nextNodesToExecute"] ?? $readyNodeIds);
        }

        return [
            "type" => "graph",
            "id" => $this->graphId,
            "status" => $status,
            "startNodeId" => $this->startNodeId,
            "entryNodeIds" => $this->entryNodeIds,
            "currentNodeId" => $currentNodeId,
            "readyNodeIds" => $readyNodeIds,
            "nextNodesToExecute" => $nextNodesToExecute,
            "path" => $path,
            "executionOrder" => $path,
            "completedNodeIds" => $completedNodeIds,
            "failedNodeIds" => $failedNodeIds,
            "interruptedNodeIds" => $interruptedNodeIds,
            "nodeStatuses" => array_map(
                static fn(MultiAgentStatus $nodeStatus): string => $nodeStatus->value,
                $nodeStatuses,
            ),
            "nodes" => array_keys($this->nodes),
            "edges" => array_map(
                static fn(GraphEdge $edge): array => [
                    "from" => $edge->from,
                    "to" => $edge->to,
                ],
                $this->edges,
            ),
            "nodeResults" => $nodeResults,
            "results" => $nodeResults,
            "interrupts" =>
                $result?->interrupts() ??
                $this->arrayList($restored["interrupts"] ?? []),
            'executorSnapshots' => $result?->status() === MultiAgentStatus::Interrupted
                ? ExecutionSupport::takeInterruptedSnapshots($this->nodes) : ($restored['executorSnapshots'] ?? []),
            'invocationContext' => $result?->invocationContext?->exportState() ?? ($restored['invocationContext'] ?? null),
            "shared" => $shared,
            "reason" =>
                $result?->failureReason() ??
                $this->stringOrNull($restored["reason"] ?? null),
            "currentInput" => $this->currentTask->offsetExists(0)
                ? $this->currentTask->offsetGet(0)
                : ($restored["currentInput"] ?? null),
            // Cumulative accounting is persisted so the overall-timeout budget and
            // the reported totals survive a serialize/deserialize round trip.
            "accumulatedUsage" =>
                $result?->accumulatedUsage()->toArray() ??
                ($this->arrayKeyed($restored["accumulatedUsage"] ?? [])),
            "accumulatedMetrics" =>
                $result?->accumulatedMetrics()->toArray() ??
                ($this->arrayKeyed($restored["accumulatedMetrics"] ?? [])),
            "executionCount" =>
                $result instanceof GraphRunResult
                    ? $result->executionCount
                    : (int) ($restored["executionCount"] ?? 0),
            "executionTime" =>
                $result instanceof GraphRunResult
                    ? $result->executionTime
                    : (int) ($restored["executionTime"] ?? 0),
        ];
    }

    /** @param array<string, mixed> $payload */
    public function deserializeState(array $payload): void
    {
        if (($payload["type"] ?? null) !== "graph") {
            throw new \InvalidArgumentException(
                "Serialized multi-agent state is not a graph payload.",
            );
        }

        if (
            isset($payload["id"]) &&
            is_string($payload["id"]) &&
            $payload["id"] !== $this->graphId
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Graph state id mismatch: expected "%s", got "%s".',
                    $this->graphId,
                    $payload["id"],
                ),
            );
        }

        $this->currentTask->exchangeArray([]);

        // No frontier means the previous invocation ended, not a cached result to replay.
        // Retain compatibility with older interrupted snapshots lacking an explicit frontier.
        if (
            $this->statusFromPayload($payload) === MultiAgentStatus::Failed ||
            ($payload["nextNodesToExecute"] ?? null) === [] ||
            ($this->statusFromPayload($payload) === MultiAgentStatus::Completed &&
                !isset($payload["nextNodesToExecute"]))
        ) {
            foreach ($this->nodes as $nodeId => $executor) {
                ExecutionSupport::restoreSnapshot($executor, $this->nodeSnapshots[$nodeId] ?? null);
            }
            $this->latestRunState->clear();
            $this->nodeStatuses->exchangeArray([]);
            $this->restoredState->clear();
            $this->initialSharedContext->replace($this->seedSharedContext->all());
            return;
        }

        if (is_array($payload["shared"] ?? null)) {
            $this->initialSharedContext->replace($this->stringKeyed($payload["shared"]));
        }

        // A restored payload replaces the committed run state, mirroring upstream
        // deserialize_state overwriting the live GraphState.
        $this->latestRunState->clear();
        $this->nodeStatuses->exchangeArray($this->restoredNodeStatuses($payload));
        $this->restoredState->restore($payload);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, MultiAgentStatus>
     */
    private function restoredNodeStatuses(?array $payload): array
    {
        $statuses = [];
        foreach ($this->arrayKeyed($payload["nodeStatuses"] ?? []) as $nodeId => $status) {
            if (isset($this->nodes[$nodeId])) {
                $statuses[$nodeId] = $this->statusFromValue($status);
            }
        }

        return $statuses;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return list<GraphNodeResult>
     */
    private function restoredGraphHistory(?array $payload): array
    {
        if ($payload === null) {
            return [];
        }

        $items = $this->arrayList(
            $payload["nodeResults"] ?? ($payload["results"] ?? []),
        );
        $path = $this->stringList(
            $payload["path"] ?? ($payload["executionOrder"] ?? []),
        );
        if ($items === [] && $path !== []) {
            foreach ($path as $nodeId) {
                $items[] = [
                    "nodeId" => $nodeId,
                    "status" => MultiAgentStatus::Completed->value,
                    "text" => "",
                ];
            }
        }

        $history = [];
        $lastIndex = count($items) - 1;
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $nodeId =
                $this->stringOrNull(
                    $item["nodeId"] ??
                        ($item["node_id"] ?? ($item["id"] ?? null)),
                ) ??
                ($path[$index] ?? null);
            if ($nodeId === null || !isset($this->nodes[$nodeId])) {
                continue;
            }

            $status = $this->statusFromValue(
                $item["status"] ??
                    ($index === $lastIndex
                        ? $payload["status"] ?? null
                        : MultiAgentStatus::Completed->value),
            );
            $text = $this->stringOrNull($item["text"] ?? null) ?? "";
            $interrupts = $this->arrayList($item["interrupts"] ?? []);
            $history[] = new GraphNodeResult(
                nodeId: $nodeId,
                agent: $this->nodes[$nodeId],
                result: ExecutionSupport::syntheticAgentResult(
                    $text,
                    $status,
                    $interrupts,
                ),
                status: $status,
                executionTime: (int) ($item["executionTime"] ?? 0),
                accumulatedUsage: Usage::fromArray(
                    $this->arrayKeyed($item["accumulatedUsage"] ?? []),
                ),
                accumulatedMetrics: ExecutionSupport::metricsFromArray(
                    $this->arrayKeyed($item["accumulatedMetrics"] ?? []),
                ),
                executionCount: (int) ($item["executionCount"] ?? 0),
            );
        }

        return $history;
    }

    /** @param array<string, mixed>|null $payload */
    private function restoredSharedContext(?array $payload): ?SharedContext
    {
        if ($payload === null || !is_array($payload["shared"] ?? null)) {
            return null;
        }

        return SharedContext::fromArray($this->stringKeyed($payload["shared"]));
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return string|ContentBlock|list<ContentBlock|array<string, mixed>>
     */
    private function restoredCurrentInput(
        ?array $payload,
        string|ContentBlock|array $input,
        bool $hasResponses,
    ): string|ContentBlock|array {
        // An interrupted run resumes with the caller's response as the pending task,
        // mirroring upstream `resume(task)` applying the interrupt response to the
        // restored state rather than reusing the interrupted node's recorded output.
        if (
            !$hasResponses && $payload !== null &&
            $this->statusFromPayload($payload) === MultiAgentStatus::Interrupted
        ) {
            return $input;
        }

        return ExecutionSupport::restoreInput($payload['currentInput'] ?? null, $hasResponses ? '' : $input);
    }

    /**
     * Nodes scheduled for the first batch of this invocation.
     *
     * Mirrors upstream `_execute_graph`: an interrupted resume re-runs only the
     * nodes whose completion was recorded, a session resume uses the persisted
     * next-node list, and a fresh invocation starts at the entry points.
     *
     * @param array<string, mixed>|null $payload
     * @param list<GraphNodeResult> $history
     * @return list<string>
     */
    private function initialReadyNodeIds(
        ?array $payload,
        array $history,
    ): array {
        if ($payload === null) {
            return $this->entryNodeIds;
        }

        foreach (
            [
                "nextNodesToExecute",
                "readyNodeIds",
                "ready",
            ] as $key
        ) {
            $ids = $this->stringList($payload[$key] ?? []);
            if ($ids !== []) {
                return $ids;
            }
        }

        $current = $this->stateString($payload, "currentNodeId", "current");
        if ($current !== null && isset($this->nodes[$current])) {
            return [$current];
        }

        return $this->entryNodeIds;
    }

    /**
     * Nodes that became ready after the given batch completed.
     *
     * A node becomes ready as soon as at least one inbound edge from the completed
     * batch is satisfied, mirroring upstream `_find_newly_ready_nodes`. Failed nodes
     * are excluded before collecting candidates or evaluating conditions, pruning
     * their outgoing branches without blocking successful siblings.
     *
     * @param list<string> $batch
     * @param array<string, GraphNodeResult> $results
     * @param array<string, mixed> $invocationState
     * @return list<string>
     */
    private function findNewlyReadyNodeIds(
        array $batch,
        array $results,
        array $invocationState,
    ): array {
        $batch = array_values(array_filter(
            $batch,
            static fn(string $nodeId): bool => ($results[$nodeId] ?? null)?->status !== MultiAgentStatus::Failed,
        ));
        if ($batch === []) {
            return [];
        }

        $candidates = [];
        foreach ($this->edges as $edge) {
            if (!in_array($edge->from, $batch, true)) {
                continue;
            }

            if (!in_array($edge->to, $candidates, true)) {
                $candidates[] = $edge->to;
            }
        }

        $newlyReady = [];
        foreach ($candidates as $nodeId) {
            if (in_array($nodeId, $batch, true)) {
                continue;
            }

            if (
                $this->isNodeReadyWithConditions(
                    $nodeId,
                    $batch,
                    $results,
                    $invocationState,
                )
            ) {
                $newlyReady[] = $nodeId;
            }
        }

        return $newlyReady;
    }

    /**
     * @param list<string> $batch
     * @param array<string, GraphNodeResult> $results
     * @param array<string, mixed> $invocationState
     */
    private function isNodeReadyWithConditions(
        string $nodeId,
        array $batch,
        array $results,
        array $invocationState,
    ): bool {
        foreach ($this->edges as $edge) {
            if ($edge->to !== $nodeId) {
                continue;
            }

            if (!in_array($edge->from, $batch, true)) {
                continue;
            }

            if (
                $edge->allows(
                    $this->sourceResult($edge->from, $results),
                    $this->historyOf($results, []),
                    $invocationState,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build a node's input from the dependency results it actually receives.
     *
     * Mirrors upstream `_build_node_input`: only predecessors that completed
     * successfully contribute output, the task is passed through when nothing
     * upstream ran, a single dependency contributes its text, and a fan-in joins
     * the text of every satisfied predecessor. Reasoning blocks are never
     * forwarded because dependency output is reduced to text.
     *
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $task
     * @param array<string, GraphNodeResult> $results
     * @param array<string, true> $completed
     * @param array<string, mixed> $invocationState
     * @return string|ContentBlock|list<ContentBlock|array<string, mixed>>
     */
    private function buildNodeInput(
        string $nodeId,
        string|ContentBlock|array $task,
        array $results,
        array $completed,
        array $invocationState,
    ): string|ContentBlock|array {
        $dependencyTexts = [];
        $history = $this->historyOf($results, $completed);

        foreach ($this->edges as $edge) {
            if ($edge->to !== $nodeId) {
                continue;
            }

            if (!isset($completed[$edge->from])) {
                continue;
            }

            $source = $results[$edge->from] ?? null;
            if (!$source instanceof GraphNodeResult) {
                continue;
            }

            if (
                !$edge->allows(
                    $source,
                    $history,
                    $invocationState,
                )
            ) {
                continue;
            }

            $dependencyTexts[$edge->from] = $source;
        }

        if ($dependencyTexts === []) {
            return $task;
        }

        $nodeInput = is_string($task)
            ? [new TextBlock("Original Task: " . $task)]
            : [new TextBlock("Original Task:"), ...($task instanceof ContentBlock ? [$task] : $task)];
        $nodeInput[] = new TextBlock("\nInputs from previous nodes:");
        foreach ($dependencyTexts as $dependencyId => $source) {
            $nodeInput[] = new TextBlock("\nFrom " . $dependencyId . ":");
            foreach ($source->agentResults() as $agentResult) {
                $nodeInput[] = $agentResult->structuredOutput === null
                    ? new TextBlock("  - Agent: " . $agentResult->text())
                    : new TextBlock(Json::encode($agentResult->structuredOutput));
            }
        }

        return $nodeInput;
    }

    /**
     * Node ids that should run when a persisted graph state is resumed.
     *
     * Mirrors upstream `_compute_ready_nodes_for_resume`: an entry-point node is
     * always ready, and every other node is ready once all *live* inbound edges are
     * satisfied. Live sources are the touched nodes (completed, interrupted, failed)
     * plus the pending sources that will still run on resume — which is what keeps a
     * fan-in node out of the resume batch while a parallel sibling is still in flight,
     * while excluding edges from bypassed dead branches that will never fire.
     *
     * @param list<GraphNodeResult> $history
     * @param array<string, mixed> $invocationState
     * @param array<string, MultiAgentStatus> $nodeStatuses
     * @return list<string>
     */
    private function computeReadyNodeIdsForResume(
        array $history,
        array $invocationState,
        array $nodeStatuses = [],
    ): array {
        if ($history === [] && $nodeStatuses === []) {
            return [];
        }

        $results = $this->indexResults($history);
        $completed = $this->indexStatus($history, MultiAgentStatus::Completed, $nodeStatuses);
        $failed = $this->indexStatus($history, MultiAgentStatus::Failed, $nodeStatuses);
        $interrupted = $this->indexStatus(
            $history,
            MultiAgentStatus::Interrupted,
            $nodeStatuses,
        );
        $inFlight = $this->indexStatus($history, MultiAgentStatus::Executing, $nodeStatuses)
            + $this->indexStatus($history, MultiAgentStatus::Dispatched, $nodeStatuses);
        $pendingSources = $this->computePendingSources(
            $completed,
            $inFlight,
            $results,
            $invocationState,
        );

        $ready = [];
        foreach (array_keys($this->nodes) as $nodeId) {
            if (isset($completed[$nodeId])) {
                continue;
            }

            $incoming = $this->incomingEdges($nodeId);
            if ($incoming === []) {
                $ready[] = $nodeId;

                continue;
            }

            if (
                $this->isNodeReadyForResume(
                    $nodeId,
                    $incoming,
                    $completed,
                    $failed,
                    $interrupted,
                    $pendingSources,
                    $results,
                    $invocationState,
                )
            ) {
                $ready[] = $nodeId;
            }
        }

        return $ready;
    }

    /**
     * Not-yet-completed nodes that will still run when execution resumes.
     *
     * Seeded by executing/dispatched nodes and by the completed frontier, then walked forward
     * along traversable edges. A bypassed dead branch is never reached because the
     * only edge into it has a condition that evaluates to false.
     *
     * @param array<string, true> $completed
     * @param array<string, true> $inFlight
     * @param array<string, GraphNodeResult> $results
     * @param array<string, mixed> $invocationState
     * @return array<string, true>
     */
    private function computePendingSources(
        array $completed,
        array $inFlight,
        array $results,
        array $invocationState,
    ): array {
        $history = $this->historyOf($results, $completed);
        $pending = $inFlight;
        $visited = $completed + $inFlight;
        $frontier = array_keys($visited);

        while ($frontier !== []) {
            $source = array_pop($frontier);
            foreach ($this->edges as $edge) {
                if ($edge->from !== $source) {
                    continue;
                }

                $target = $edge->to;
                if (isset($visited[$target])) {
                    continue;
                }

                if (
                    !$this->isEdgeTraversable(
                        $edge,
                        $results,
                        $history,
                        $invocationState,
                    )
                ) {
                    continue;
                }

                $visited[$target] = true;
                $pending[$target] = true;
                $frontier[] = $target;
            }
        }

        return $pending;
    }

    /**
     * @param list<GraphEdge> $incoming
     * @param array<string, true> $completed
     * @param array<string, true> $failed
     * @param array<string, true> $interrupted
     * @param array<string, true> $pendingSources
     * @param array<string, GraphNodeResult> $results
     * @param array<string, mixed> $invocationState
     */
    private function isNodeReadyForResume(
        string $nodeId,
        array $incoming,
        array $completed,
        array $failed,
        array $interrupted,
        array $pendingSources,
        array $results,
        array $invocationState,
    ): bool {
        $history = $this->historyOf($results, $completed);
        $traversable = [];
        foreach ($incoming as $edge) {
            if (
                $this->isEdgeTraversable(
                    $edge,
                    $results,
                    $history,
                    $invocationState,
                )
            ) {
                $traversable[] = $edge;
            }
        }

        if ($traversable === []) {
            return false;
        }

        $liveSources = $completed + $interrupted + $failed + $pendingSources;
        $relevant = [];
        foreach ($traversable as $edge) {
            if (!isset($liveSources[$edge->from])) {
                continue;
            }

            $relevant[] = $edge;
        }

        if ($relevant === []) {
            return false;
        }

        foreach ($relevant as $edge) {
            if (!isset($completed[$edge->from])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, GraphNodeResult> $results
     * @param list<GraphNodeResult> $history
     * @param array<string, mixed> $invocationState
     */
    private function isEdgeTraversable(
        GraphEdge $edge,
        array $results,
        array $history,
        array $invocationState,
    ): bool {
        if (!$edge->isConditional()) {
            return true;
        }

        return $edge->allows(
            $this->sourceResult($edge->from, $results),
            $history,
            $invocationState,
        );
    }

    /** @return list<GraphEdge> */
    private function incomingEdges(string $nodeId): array
    {
        $incoming = [];
        foreach ($this->edges as $edge) {
            if ($edge->to === $nodeId) {
                $incoming[] = $edge;
            }
        }

        return $incoming;
    }

    /**
     * A node that has not run yet still needs a result object so legacy conditions
     * can be evaluated against it.
     *
     * @param array<string, GraphNodeResult> $results
     */
    private function sourceResult(
        string $nodeId,
        array $results,
    ): GraphNodeResult {
        $result = $results[$nodeId] ?? null;
        if ($result instanceof GraphNodeResult) {
            return $result;
        }

        $executor = $this->nodes[$nodeId] ?? null;
        if (!$executor instanceof Agent && !$executor instanceof MultiAgentOrchestrator) {
            throw new \InvalidArgumentException(
                sprintf('Graph node "%s" is not registered.', $nodeId),
            );
        }

        return new GraphNodeResult(
            nodeId: $nodeId,
            agent: $executor,
            result: ExecutionSupport::syntheticAgentResult(""),
            status: MultiAgentStatus::Pending,
        );
    }

    /**
     * @param array<string, GraphNodeResult> $results
     * @param array<string, true> $order
     * @return list<GraphNodeResult>
     */
    private function historyOf(array $results, array $order): array
    {
        $history = [];
        foreach ($results as $nodeId => $result) {
            $history[] = $result;
        }

        if ($order === []) {
            return $history;
        }

        $ordered = [];
        foreach (array_keys($order) as $nodeId) {
            if (isset($results[$nodeId])) {
                $ordered[] = $results[$nodeId];
            }
        }

        return $ordered === [] ? $history : $ordered;
    }

    /**
     * @param list<GraphNodeResult> $history
     * @return array<string, GraphNodeResult>
     */
    private function indexResults(array $history): array
    {
        $results = [];
        foreach ($history as $nodeResult) {
            $results[$nodeResult->nodeId] = $nodeResult;
        }

        return $results;
    }

    /**
     * @param list<GraphNodeResult> $history
     * @param array<string, MultiAgentStatus> $nodeStatuses
     * @return array<string, true>
     */
    private function indexStatus(
        array $history,
        MultiAgentStatus $status,
        array $nodeStatuses = [],
    ): array {
        $index = [];
        foreach ($history as $nodeResult) {
            if ($nodeResult->status !== $status) {
                continue;
            }

            $index[$nodeResult->nodeId] = true;
        }
        foreach ($nodeStatuses as $nodeId => $nodeStatus) {
            if ($nodeStatus === $status) {
                $index[$nodeId] = true;
            } else {
                unset($index[$nodeId]);
            }
        }

        return $index;
    }

    /**
     * Emit the invocation-finalized event sequence.
     *
     * Mirrors upstream `3d4cf9a1`: the after-invocation notification is dispatched
     * *before* the terminal result event, so a hook observing the result also
     * observes completed invocation cleanup. The committed execution time is folded
     * in exactly once, when the result is built.
     *
     * @return Generator<int, MultiAgentEvent, mixed, GraphRunResult>
     */
    private function finalize(GraphRunResult $result, ?\Throwable $error = null): Generator
    {
        if ($result->status() === MultiAgentStatus::Failed) {
            $this->discardPendingInterrupts();
        }
        // Commit the final result before the after-invocation hooks run, so snapshot
        // session persistence captures the completed state, mirroring upstream ordering
        // (AfterMultiAgentInvocationEvent fires after the final state is settled).
        $this->latestRunState->record($result);

        yield $this->event("multiAgentAfterInvocation", [
            "status" => $result->status()->value,
            "reason" => $result->failureReason(),
        ]);

        if ($error !== null) {
            throw $error;
        }
        yield $this->event("multiAgentResult", ["result" => $result]);

        return $result;
    }

    /** @internal This graph is a child of a failed invocation. */
    public function discardPendingInterrupts(): void
    {
        ExecutionSupport::discardPendingInterrupts($this->nodes);
        $latest = $this->latestRunState->latest();
        if ($latest instanceof GraphRunResult && $latest->status() === MultiAgentStatus::Interrupted) {
            $this->latestRunState->record($latest->withFailure('Parent invocation failed.'));
        }
        if ($this->statusFromPayload($this->restoredState->payload()) === MultiAgentStatus::Interrupted) {
            $this->restoredState->clear();
            $this->nodeStatuses->exchangeArray([]);
            $this->currentTask->exchangeArray([]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeNodeResult(GraphNodeResult $nodeResult): array
    {
        $output = $nodeResult->output();

        return [
            "nodeId" => $nodeResult->nodeId,
            "agentId" => $nodeResult->executorId(),
            "agentName" => $nodeResult->executorName(),
            "status" => $nodeResult->status()->value,
            "text" => $nodeResult->text(),
            "interrupts" => ExecutionSupport::resultInterrupts($output),
            "executionTime" => $nodeResult->executionTime,
            "accumulatedUsage" => $nodeResult->accumulatedUsage->toArray(),
            "accumulatedMetrics" => $nodeResult->accumulatedMetrics->toArray(),
            "executionCount" => $nodeResult->executionCount,
            "result" => $output->jsonSerialize(),
        ];
    }

    /**
     * @param list<GraphNodeResult> $history
     */
    private function buildResult(
        array $history,
        MultiAgentStatus $status,
        ?string $reason = null,
        ?SharedContext $shared = null,
        ?Usage $accumulatedUsage = null,
        ?Metrics $accumulatedMetrics = null,
        int $executionCount = 0,
        int $executionTimeMs = 0,
        ?InvocationContext $invocationContext = null,
    ): GraphRunResult {
        if ($history === []) {
            throw new \RuntimeException(
                "Graph invocation completed without executing any node.",
            );
        }

        return new GraphRunResult(
            steps: array_values($history),
            status: $status,
            reason: $reason,
            sharedContext: $shared,
            totalNodes: count($this->nodes),
            executionCount: $executionCount,
            executionTime: $executionTimeMs,
            invocationContext: $invocationContext,
            accumulatedUsage: $accumulatedUsage,
            accumulatedMetrics: $accumulatedMetrics,
        );
    }

    /** @param array<string, mixed>|null $payload */
    private function restoredUsage(?array $payload): Usage
    {
        if ($payload === null || !is_array($payload["accumulatedUsage"] ?? null)) {
            return new Usage();
        }

        return Usage::fromArray(
            $this->arrayKeyed($payload["accumulatedUsage"]),
        );
    }

    /** @param array<string, mixed>|null $payload */
    private function restoredMetrics(?array $payload): Metrics
    {
        if ($payload === null || !is_array($payload["accumulatedMetrics"] ?? null)) {
            return new Metrics(0.0);
        }

        return ExecutionSupport::metricsFromArray(
            $this->arrayKeyed($payload["accumulatedMetrics"]),
        );
    }

    /** @param array<string, mixed>|null $payload */
    private function restoredExecutionCount(?array $payload): int
    {
        return (int) ($payload["executionCount"] ?? 0);
    }

    /** @param array<string, mixed>|null $payload */
    private function restoredExecutionTime(?array $payload): int
    {
        return (int) ($payload["executionTime"] ?? 0);
    }

    /** @param array<string, mixed>|null $payload */
    private function statusFromPayload(?array $payload): MultiAgentStatus
    {
        return $this->statusFromValue($payload["status"] ?? null);
    }

    private function statusFromValue(mixed $value): MultiAgentStatus
    {
        if (!is_string($value)) {
            return MultiAgentStatus::Pending;
        }

        return MultiAgentStatus::tryFrom(strtolower($value)) ??
        match (strtoupper($value)) {
            "COMPLETED" => MultiAgentStatus::Completed,
            "FAILED" => MultiAgentStatus::Failed,
            "DISPATCHED" => MultiAgentStatus::Dispatched,
            "EXECUTING" => MultiAgentStatus::Executing,
            "INTERRUPTED", "CANCELLED" => MultiAgentStatus::Interrupted,
            default => MultiAgentStatus::Pending,
        };
    }

    /** @param array<string, mixed>|null $payload */
    private function stateString(
        ?array $payload,
        string $key,
        string $alias,
    ): ?string {
        if ($payload === null) {
            return null;
        }

        return $this->stringOrNull(
            $payload[$key] ?? ($payload[$alias] ?? null),
        );
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== "" ? $value : null;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $strings = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $strings[] = $item;
            }
        }

        return $strings;
    }

    /** @return list<mixed> */
    private function arrayList(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private function stringKeyed(array $value): array
    {
        $normalized = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $normalized[$key] = $item;
            }
        }

        return $normalized;
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private function arrayKeyed(mixed $value): array
    {
        return is_array($value) ? $this->stringKeyed($value) : [];
    }

    private function event(string $type, mixed $data = null): MultiAgentEvent
    {
        $event = new MultiAgentEvent($type, $data, $this);
        $this->hooks->dispatch($event);

        return $event;
    }

    private function executorType(
        Agent|MultiAgentOrchestrator $executor,
    ): string {
        return $executor instanceof MultiAgentOrchestrator
            ? "multiagent"
            : "agent";
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private function failedNode(string $nodeId, string $reason): GraphNodeResult
    {
        $this->nodeStatuses->offsetSet($nodeId, MultiAgentStatus::Failed);

        return new GraphNodeResult(
            $nodeId,
            $this->nodes[$nodeId],
            ExecutionSupport::syntheticAgentResult($reason, MultiAgentStatus::Failed),
            MultiAgentStatus::Failed,
        );
    }

    /** @phpstan-impure */
    private function cancellationReason(Cancellation $abort, ?CancellationSignal $caller, float $startedAt): ?string
    {
        if ($caller?->isCancelled()) {
            return 'Graph execution cancelled.';
        }
        if ($abort->isRequested() || ($this->overallTimeout !== null && microtime(true) - $startedAt > $this->overallTimeout)) {
            return $this->overallTimeoutReason();
        }

        return null;
    }

    private function nodeTimeoutReason(string $nodeId): string
    {
        return sprintf(
            'Node "%s" execution timed out after %.6F seconds.',
            $nodeId,
            $this->nodeTimeout ?? 0.0,
        );
    }

    private function overallTimeoutReason(): string
    {
        return sprintf(
            "Graph execution timed out after %.6F seconds.",
            $this->overallTimeout ?? 0.0,
        );
    }

    private function assertTimeout(?float $timeout, string $label): void
    {
        if ($timeout !== null && (!is_finite($timeout) || $timeout <= 0.0)) {
            throw new \InvalidArgumentException(
                sprintf("%s must be greater than zero.", $label),
            );
        }
    }
}
