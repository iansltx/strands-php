<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\AgentResult;

interface MultiAgentRunResult extends \JsonSerializable
{
    public function status(): MultiAgentStatus;

    public function last(): MultiAgentStepResult;

    /** @return list<MultiAgentStepResult> */
    public function nodeResults(): array;

    public function text(): string;

    /** @return list<string> */
    public function path(): array;

    /** @return list<AgentResult> */
    public function agentResults(): array;

    /** @return list<mixed> */
    public function interrupts(): array;

    public function shared(): SharedContext;

    public function failureReason(): ?string;
}
