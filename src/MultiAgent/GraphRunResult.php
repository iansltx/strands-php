<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\AgentResult;
use Strands\Agent\InvocationContext;
use Strands\Models\Metrics;
use Strands\Models\Usage;

final readonly class GraphRunResult implements MultiAgentRunResult, MultiAgentAccounting
{
    /** @var list<GraphNodeResult> */
    public array $steps;

    private SharedContext $sharedContext;

    private Usage $accumulatedUsage;

    private Metrics $accumulatedMetrics;

    /**
     * @param list<GraphNodeResult> $steps
     * @phpstan-param list<GraphNodeResult> $steps
     */
    public function __construct(
        array $steps,
        public MultiAgentStatus $status = MultiAgentStatus::Completed,
        public ?string $reason = null,
        ?SharedContext $sharedContext = null,
        public int $totalNodes = 0,
        public int $executionCount = 0,
        public int $executionTime = 0,
        ?Usage $accumulatedUsage = null,
        ?Metrics $accumulatedMetrics = null,
        public ?InvocationContext $invocationContext = null,
    ) {
        if ($steps === []) {
            throw new \InvalidArgumentException(
                "Graph run result requires at least one step.",
            );
        }

        $this->steps = array_values($steps);
        $this->sharedContext = $sharedContext ?? new SharedContext();
        $this->accumulatedUsage = $accumulatedUsage ?? new Usage();
        $this->accumulatedMetrics = $accumulatedMetrics ?? new Metrics(0.0);
    }

    public function status(): MultiAgentStatus
    {
        return $this->status;
    }

    /** @internal */
    public function withFailure(string $reason): self
    {
        return clone($this, ['status' => MultiAgentStatus::Failed, 'reason' => $reason]);
    }

    public function last(): GraphNodeResult
    {
        return $this->steps[count($this->steps) - 1];
    }

    public function result(): AgentResult|MultiAgentRunResult
    {
        return $this->last()->result;
    }

    public function finalNodeId(): string
    {
        return $this->last()->nodeId;
    }

    public function text(): string
    {
        return $this->last()->text();
    }

    /** @return list<string> */
    public function path(): array
    {
        return array_map(
            static fn(GraphNodeResult $step): string => $step->nodeId,
            $this->steps,
        );
    }

    /** @return list<GraphNodeResult> */
    public function nodeResults(): array
    {
        return $this->steps;
    }

    /**
     * Node ids in execution order. Mirrors upstream `GraphResult.execution_order`.
     *
     * @return list<string>
     */
    public function executionOrder(): array
    {
        return $this->path();
    }

    /** @return list<AgentResult> */
    public function agentResults(): array
    {
        $results = [];
        foreach ($this->steps as $step) {
            array_push($results, ...$step->agentResults());
        }

        return $results;
    }

    /** @return list<mixed> */
    public function interrupts(): array
    {
        if ($this->status === MultiAgentStatus::Failed) {
            return [];
        }

        $interrupts = [];
        foreach ($this->steps as $step) {
            array_push(
                $interrupts,
                ...ExecutionSupport::resultInterrupts($step->result),
            );
        }

        return $interrupts;
    }

    public function shared(): SharedContext
    {
        return $this->sharedContext;
    }

    public function failureReason(): ?string
    {
        return $this->reason;
    }

    public function executionCount(): int
    {
        return $this->executionCount;
    }

    public function executionTime(): int
    {
        return $this->executionTime;
    }

    public function accumulatedUsage(): Usage
    {
        return $this->accumulatedUsage;
    }

    public function accumulatedMetrics(): Metrics
    {
        return $this->accumulatedMetrics;
    }

    /**
     * Distinct nodes that completed successfully.
     *
     * @return list<string>
     */
    public function completedNodeIds(): array
    {
        return $this->nodeIdsWithStatus(MultiAgentStatus::Completed);
    }

    /**
     * Distinct nodes that reported a failed status.
     *
     * @return list<string>
     */
    public function failedNodeIds(): array
    {
        return $this->nodeIdsWithStatus(MultiAgentStatus::Failed);
    }

    /** @return list<string> */
    public function interruptedNodeIds(): array
    {
        return $this->nodeIdsWithStatus(MultiAgentStatus::Interrupted);
    }

    public function completedNodes(): int
    {
        return count($this->completedNodeIds());
    }

    public function failedNodes(): int
    {
        return count($this->failedNodeIds());
    }

    public function interruptedNodes(): int
    {
        return count($this->interruptedNodeIds());
    }

    /** @return list<string> */
    public function entryPoints(): array
    {
        $ids = [];
        foreach ($this->steps as $step) {
            $ids[$step->nodeId] = true;
        }

        return array_keys($ids);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            "status" => $this->status->value,
            "finalNodeId" => $this->finalNodeId(),
            "steps" => $this->steps,
            "sharedContext" => $this->shared(),
            "reason" => $this->reason,
            "totalNodes" => $this->totalNodes,
            "executionCount" => $this->executionCount,
            "executionTime" => $this->executionTime,
            "accumulatedUsage" => $this->accumulatedUsage->toArray(),
            "accumulatedMetrics" => $this->accumulatedMetrics->toArray(),
            "completedNodes" => $this->completedNodes(),
            "failedNodes" => $this->failedNodes(),
            "interruptedNodes" => $this->interruptedNodes(),
            "executionOrder" => $this->executionOrder(),
        ];
    }

    /** @return list<string> */
    private function nodeIdsWithStatus(MultiAgentStatus $status): array
    {
        $ids = [];
        foreach ($this->steps as $step) {
            if ($step->status !== $status) {
                continue;
            }

            $ids[$step->nodeId] = true;
        }

        return array_keys($ids);
    }
}
