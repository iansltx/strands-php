<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\AgentResult;

final readonly class GraphRunResult implements MultiAgentRunResult
{
    /** @var list<GraphNodeResult> */
    public array $steps;

    private SharedContext $sharedContext;

    /**
     * @param list<GraphNodeResult> $steps
     * @phpstan-param list<GraphNodeResult> $steps
     */
    public function __construct(
        array $steps,
        public MultiAgentStatus $status = MultiAgentStatus::Completed,
        public ?string $reason = null,
        ?SharedContext $sharedContext = null,
    ) {
        if ($steps === []) {
            throw new \InvalidArgumentException(
                "Graph run result requires at least one step.",
            );
        }

        $this->steps = array_values($steps);
        $this->sharedContext = $sharedContext ?? new SharedContext();
    }

    public function status(): MultiAgentStatus
    {
        return $this->status;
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

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            "status" => $this->status->value,
            "finalNodeId" => $this->finalNodeId(),
            "steps" => $this->steps,
            "sharedContext" => $this->shared(),
            "reason" => $this->reason,
        ];
    }
}
