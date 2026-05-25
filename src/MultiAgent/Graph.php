<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Generator;
use Strands\Agent\Agent;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Snapshot;
use Strands\Messages\ContentBlock;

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

    private RestoredMultiAgentState $restoredState;

    /**
     * @param array<string, Agent|MultiAgentOrchestrator> $nodes
     * @param list<GraphEdge> $edges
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
        $this->restoredState = new RestoredMultiAgentState();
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

    public function sharedContext(): SharedContext
    {
        return $this->initialSharedContext->copy();
    }

    /**
     * @param callable(MultiAgentEvent): void $callback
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

        return $stream->getReturn();
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, GraphRunResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        $restored = $this->restoredState->consume();
        $history = $this->restoredGraphHistory($restored);
        $shared =
            $this->restoredSharedContext($restored) ??
            $this->initialSharedContext->copy();
        $currentNodeId = $this->restoredCurrentNodeId($restored, $history);
        $currentInput = $this->restoredCurrentInput(
            $restored,
            $input,
            $history,
        );
        if (
            $history !== [] &&
            $history[count($history) - 1]->nodeId === $currentNodeId &&
            $history[count($history) - 1]->status() !==
                MultiAgentStatus::Completed
        ) {
            array_pop($history);
        }

        $visited = [];
        foreach ($history as $stepResult) {
            $visited[$stepResult->nodeId] = true;
        }
        $startedAt = microtime(true);

        yield $this->event("multiAgentBeforeInvocation", [
            "type" => "graph",
            "id" => $this->graphId,
            "input" => ExecutionSupport::inputToText($input),
            "restored" => $restored !== null,
        ]);

        if (
            $restored !== null &&
            $history !== [] &&
            $this->statusFromPayload($restored) === MultiAgentStatus::Completed
        ) {
            $result = new GraphRunResult(
                $history,
                MultiAgentStatus::Completed,
                $this->stringOrNull($restored["reason"] ?? null),
                $shared,
            );
            yield $this->event("multiAgentResult", ["result" => $result]);
            yield $this->event("multiAgentAfterInvocation", [
                "status" => $result->status()->value,
            ]);

            return $result;
        }

        for ($step = count($history); $step < $this->maxSteps; $step++) {
            if (
                $history !== [] &&
                $this->isOverallTimeoutExceeded($startedAt)
            ) {
                $reason = $this->overallTimeoutReason();
                $result = new GraphRunResult(
                    $history,
                    MultiAgentStatus::Failed,
                    $reason,
                    $shared,
                );
                yield $this->event("multiAgentTimeout", [
                    "scope" => "overall",
                    "reason" => $reason,
                ]);
                yield $this->event("multiAgentResult", ["result" => $result]);
                yield $this->event("multiAgentAfterInvocation", [
                    "status" => $result->status()->value,
                    "reason" => $reason,
                ]);

                return $result;
            }

            if ($this->resetOnRevisit && isset($visited[$currentNodeId])) {
                ExecutionSupport::restoreSnapshot(
                    $this->nodes[$currentNodeId],
                    $this->nodeSnapshots[$currentNodeId] ?? null,
                );
                yield $this->event("multiAgentNodeReset", [
                    "nodeId" => $currentNodeId,
                ]);
            }

            $visited[$currentNodeId] = true;
            $agent = $this->nodes[$currentNodeId];
            yield $this->event("multiAgentBeforeNode", [
                "nodeId" => $currentNodeId,
                "step" => $step + 1,
            ]);
            yield $this->event("multiAgentNodeStart", [
                "nodeId" => $currentNodeId,
                "nodeType" => $this->executorType($agent),
                "step" => $step + 1,
            ]);

            $nodeStartedAt = microtime(true);
            $executionStream = ExecutionSupport::stream(
                $agent,
                $currentInput,
                $options,
            );
            foreach ($executionStream as $event) {
                yield $this->event("multiAgentNodeStream", [
                    "nodeId" => $currentNodeId,
                    "event" => $event,
                ]);
            }

            $execution = $executionStream->getReturn();
            $elapsed = microtime(true) - $nodeStartedAt;
            $status = ExecutionSupport::resultStatus($execution);
            $reason = null;
            if ($this->isNodeTimeoutExceeded($elapsed)) {
                $status = MultiAgentStatus::Failed;
                $reason = $this->nodeTimeoutReason($currentNodeId);
            }

            $nodeResult = new GraphNodeResult(
                nodeId: $currentNodeId,
                agent: $agent,
                result: $execution,
                status: $status,
            );
            $history[] = $nodeResult;
            $shared->addContext($currentNodeId, "output", $nodeResult->text());

            yield $this->event("multiAgentNodeStop", [
                "nodeId" => $currentNodeId,
                "status" => $nodeResult->status()->value,
                "elapsedSeconds" => $elapsed,
                "result" => $nodeResult,
                "reason" => $reason,
            ]);
            yield $this->event("multiAgentAfterNode", [
                "nodeId" => $currentNodeId,
                "status" => $nodeResult->status()->value,
            ]);

            if ($reason !== null) {
                $result = new GraphRunResult(
                    $history,
                    MultiAgentStatus::Failed,
                    $reason,
                    $shared,
                );
                yield $this->event("multiAgentNodeTimeout", [
                    "nodeId" => $currentNodeId,
                    "reason" => $reason,
                ]);
                yield $this->event("multiAgentResult", ["result" => $result]);
                yield $this->event("multiAgentAfterInvocation", [
                    "status" => $result->status()->value,
                    "reason" => $reason,
                ]);

                return $result;
            }

            if ($nodeResult->status() !== MultiAgentStatus::Completed) {
                $result = new GraphRunResult(
                    $history,
                    $nodeResult->status(),
                    sharedContext: $shared,
                );
                if ($nodeResult->status() === MultiAgentStatus::Interrupted) {
                    yield $this->event("multiAgentNodeInterrupt", [
                        "nodeId" => $currentNodeId,
                        "interrupts" => ExecutionSupport::resultInterrupts(
                            $execution,
                        ),
                    ]);
                }
                yield $this->event("multiAgentResult", ["result" => $result]);
                yield $this->event("multiAgentAfterInvocation", [
                    "status" => $result->status()->value,
                ]);

                return $result;
            }

            if ($this->isOverallTimeoutExceeded($startedAt)) {
                $reason = $this->overallTimeoutReason();
                $result = new GraphRunResult(
                    $history,
                    MultiAgentStatus::Failed,
                    $reason,
                    $shared,
                );
                yield $this->event("multiAgentTimeout", [
                    "scope" => "overall",
                    "reason" => $reason,
                ]);
                yield $this->event("multiAgentResult", ["result" => $result]);
                yield $this->event("multiAgentAfterInvocation", [
                    "status" => $result->status()->value,
                    "reason" => $reason,
                ]);

                return $result;
            }

            $nextEdge = $this->nextEdge($currentNodeId, $nodeResult, $history);
            if ($nextEdge === null) {
                $result = new GraphRunResult(
                    $history,
                    MultiAgentStatus::Completed,
                    sharedContext: $shared,
                );
                yield $this->event("multiAgentResult", ["result" => $result]);
                yield $this->event("multiAgentAfterInvocation", [
                    "status" => $result->status()->value,
                ]);

                return $result;
            }

            yield $this->event("multiAgentHandoff", [
                "fromNodeIds" => [$currentNodeId],
                "toNodeIds" => [$nextEdge->to],
                "from" => $currentNodeId,
                "to" => $nextEdge->to,
            ]);

            $currentNodeId = $nextEdge->to;
            $currentInput = $nodeResult->text();
        }

        throw new \RuntimeException(
            sprintf("Graph exceeded max steps (%d).", $this->maxSteps),
        );
    }

    /** @return array<string, mixed> */
    public function serializeState(?GraphRunResult $result = null): array
    {
        $restored = $result === null ? $this->restoredState->payload() : null;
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
                : MultiAgentStatus::Pending->value);
        $shared =
            $result?->shared()->all() ??
            (is_array($restored["shared"] ?? null)
                ? $this->stringKeyed($restored["shared"])
                : $this->initialSharedContext->all());
        $currentNodeId =
            $this->stateString($restored, "currentNodeId", "current") ??
            ($status === MultiAgentStatus::Pending->value
                ? $this->startNodeId
                : null);
        $readyNodeIds = $this->stringList(
            $restored["readyNodeIds"] ?? ($restored["ready"] ?? []),
        );
        if ($readyNodeIds === [] && $currentNodeId !== null) {
            $readyNodeIds = [$currentNodeId];
        }

        return [
            "type" => "graph",
            "id" => $this->graphId,
            "status" => $status,
            "startNodeId" => $this->startNodeId,
            "currentNodeId" => $currentNodeId,
            "readyNodeIds" => $readyNodeIds,
            "path" => $path,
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
            "shared" => $shared,
            "reason" =>
                $result?->failureReason() ??
                $this->stringOrNull($restored["reason"] ?? null),
            "currentInput" => $this->stringOrNull(
                $restored["currentInput"] ?? null,
            ),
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

        if (is_array($payload["shared"] ?? null)) {
            $this->initialSharedContext->replace(
                $this->stringKeyed($payload["shared"]),
            );
        }

        $this->restoredState->restore($payload);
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
        $path = $this->stringList($payload["path"] ?? []);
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
     * @param list<GraphNodeResult> $history
     */
    private function restoredCurrentNodeId(
        ?array $payload,
        array $history,
    ): string {
        $current = $this->stateString($payload, "currentNodeId", "current");
        if ($current !== null && isset($this->nodes[$current])) {
            return $current;
        }

        foreach (
            $this->stringList(
                $payload["readyNodeIds"] ?? ($payload["ready"] ?? []),
            ) as $nodeId
        ) {
            if (isset($this->nodes[$nodeId])) {
                return $nodeId;
            }
        }

        if ($history !== []) {
            $last = $history[count($history) - 1];
            if ($last->status() === MultiAgentStatus::Completed) {
                $next = $this->nextEdge($last->nodeId, $last, $history);
                if ($next instanceof GraphEdge) {
                    return $next->to;
                }
            }

            return $last->nodeId;
        }

        return $this->startNodeId;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @param list<GraphNodeResult> $history
     * @return string|ContentBlock|list<ContentBlock|array<string, mixed>>
     */
    private function restoredCurrentInput(
        ?array $payload,
        string|ContentBlock|array $input,
        array $history,
    ): string|ContentBlock|array {
        $currentInput = $this->stringOrNull($payload["currentInput"] ?? null);
        if ($currentInput !== null) {
            return $currentInput;
        }

        if ($history !== []) {
            return $history[count($history) - 1]->text();
        }

        return $input;
    }

    /** @return array<string, mixed> */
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
            "result" => $output->jsonSerialize(),
        ];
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
     * @param list<GraphNodeResult> $history
     */
    private function nextEdge(
        string $nodeId,
        GraphNodeResult $result,
        array $history,
    ): ?GraphEdge {
        foreach ($this->edges as $edge) {
            if ($edge->from !== $nodeId) {
                continue;
            }

            if ($edge->allows($result, $history)) {
                return $edge;
            }
        }

        return null;
    }

    private function event(string $type, mixed $data = null): MultiAgentEvent
    {
        $event = new MultiAgentEvent($type, $data);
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

    private function isNodeTimeoutExceeded(float $elapsed): bool
    {
        return $this->nodeTimeout !== null && $elapsed > $this->nodeTimeout;
    }

    private function isOverallTimeoutExceeded(float $startedAt): bool
    {
        return $this->overallTimeout !== null &&
            microtime(true) - $startedAt > $this->overallTimeout;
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
        if ($timeout !== null && $timeout <= 0.0) {
            throw new \InvalidArgumentException(
                sprintf("%s must be greater than zero.", $label),
            );
        }
    }
}
