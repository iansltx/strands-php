<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\Agent;
use Strands\Agent\AgentResult;
use Strands\Models\Metrics;
use Strands\Models\Usage;

final readonly class GraphNodeResult implements MultiAgentStepResult
{
    public function __construct(
        public string $nodeId,
        public Agent|MultiAgentOrchestrator $agent,
        public AgentResult|MultiAgentRunResult $result,
        public MultiAgentStatus $status = MultiAgentStatus::Completed,
        public int $executionTime = 0,
        public Usage $accumulatedUsage = new Usage(),
        public Metrics $accumulatedMetrics = new Metrics(0.0),
        public int $executionCount = 0,
    ) {
        if ($nodeId === "") {
            throw new \InvalidArgumentException(
                "Graph node result id must be a non-empty string.",
            );
        }
    }

    public function nodeId(): string
    {
        return $this->nodeId;
    }

    public function executorId(): string
    {
        return ExecutionSupport::executorId($this->agent);
    }

    public function executorName(): string
    {
        return ExecutionSupport::executorName($this->agent);
    }

    public function status(): MultiAgentStatus
    {
        return $this->status;
    }

    public function output(): AgentResult|MultiAgentRunResult
    {
        return $this->result;
    }

    public function text(): string
    {
        return ExecutionSupport::resultText($this->result);
    }

    /**
     * All agent results produced by this node, flattened when the executor is a
     * nested orchestrator. Mirrors upstream `NodeResult.get_agent_results()`.
     *
     * @return list<AgentResult>
     */
    public function agentResults(): array
    {
        return ExecutionSupport::flattenAgentResults($this->result);
    }

    /**
     * Text-only rendering of every agent result produced by this node.
     *
     * Upstream joins dependency outputs through `str(AgentResult)`, which extracts
     * text content only, so reasoning blocks never reach downstream nodes.
     *
     * @return list<string>
     */
    public function agentResultTexts(): array
    {
        $texts = [];
        foreach ($this->agentResults() as $agentResult) {
            $texts[] = $agentResult->text();
        }

        return $texts;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            "nodeId" => $this->nodeId,
            "agentId" => $this->executorId(),
            "agentName" => $this->executorName(),
            "status" => $this->status->value,
            "result" => $this->result,
        ];
    }
}
