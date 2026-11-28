<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Messages\StopReason;
use Strands\Models\Usage;
use Strands\Telemetry\AgentInvocation;

/** Request-wide budgets checked before starting another turn. */
final readonly class Limits
{
    public function __construct(
        public ?int $turns = null,
        public ?int $outputTokens = null,
        public ?int $totalTokens = null,
        public ?int $structuredOutputAttempts = null,
    ) {
        foreach ([$turns, $outputTokens, $totalTokens, $structuredOutputAttempts] as $cap) {
            if ($cap !== null && $cap < 1) {
                throw new \InvalidArgumentException('Invocation limits must be positive integers.');
            }
        }
    }

    public function reached(?AgentInvocation $invocation): ?StopReason
    {
        if ($invocation === null) {
            return null;
        }

        return $this->reachedByUsage(count($invocation->cycles), $invocation->usage, 0);
    }

    /** @internal */
    public function reachedByUsage(int $turns, Usage $usage, int $structuredOutputFailures): ?StopReason
    {
        if ($this->turns !== null && $turns >= $this->turns) {
            return StopReason::LimitTurns;
        }
        if ($this->totalTokens !== null && $usage->totalTokens() >= $this->totalTokens) {
            return StopReason::LimitTotalTokens;
        }
        if ($this->outputTokens !== null && $usage->outputTokens >= $this->outputTokens) {
            return StopReason::LimitOutputTokens;
        }
        if ($this->structuredOutputAttempts !== null && $structuredOutputFailures >= $this->structuredOutputAttempts) {
            return StopReason::LimitStructuredOutputAttempts;
        }

        return null;
    }
}
