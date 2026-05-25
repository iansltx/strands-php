<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\Agent;
use Strands\Agent\AgentResult;

final readonly class GraphNodeResult implements MultiAgentStepResult
{
    public function __construct(
        public string $nodeId,
        public Agent|MultiAgentOrchestrator $agent,
        public AgentResult|MultiAgentRunResult $result,
        public MultiAgentStatus $status = MultiAgentStatus::Completed,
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

    /** @return list<AgentResult> */
    public function agentResults(): array
    {
        return ExecutionSupport::flattenAgentResults($this->result);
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
