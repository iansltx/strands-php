<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\AgentResult;

interface MultiAgentStepResult extends \JsonSerializable
{
    public function nodeId(): string;

    public function executorId(): string;

    public function executorName(): string;

    public function status(): MultiAgentStatus;

    public function output(): AgentResult|MultiAgentRunResult;

    public function text(): string;

    /** @return list<AgentResult> */
    public function agentResults(): array;
}
