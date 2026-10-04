<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\Agent;
use Strands\Agent\AgentResult;

final readonly class SwarmMemberResult implements MultiAgentStepResult, \Stringable
{
    public function __construct(
        public string $memberId,
        public Agent|MultiAgentOrchestrator $agent,
        public AgentResult|MultiAgentRunResult $result,
        public MultiAgentStatus $status = MultiAgentStatus::Completed,
    ) {
        if ($memberId === "") {
            throw new \InvalidArgumentException(
                "Swarm member id must be a non-empty string.",
            );
        }
    }

    public function nodeId(): string
    {
        return $this->memberId;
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
     * Human-readable string form, mirroring upstream `NodeResult.__str__`.
     *
     * Delegates to the inner result's string representation: an AgentResult renders its text
     * content, and a nested multi-agent result renders recursively. Unlike upstream, PHP appends
     * no framework separator newline to `AgentResult::text()`, so the payload is returned verbatim
     * and all user-owned whitespace (indentation, markdown hard-breaks, trailing newlines) is
     * preserved.
     */
    public function __toString(): string
    {
        if ($this->result instanceof \Stringable) {
            return $this->result->__toString();
        }

        return $this->text();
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
            "memberId" => $this->memberId,
            "agentId" => $this->executorId(),
            "agentName" => $this->executorName(),
            "status" => $this->status->value,
            "result" => $this->result,
        ];
    }
}
