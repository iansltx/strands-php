<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Messages\StopReason;
use Strands\Telemetry\AgentInvocation;

/** Soft per-invocation budgets, evaluated after complete model/tool turns. */
final readonly class Limits
{
    public function __construct(
        public ?int $turns = null,
        public ?int $outputTokens = null,
        public ?int $totalTokens = null,
    ) {
        foreach ([$turns, $outputTokens, $totalTokens] as $cap) {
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

        if ($this->turns !== null && count($invocation->cycles) >= $this->turns) {
            return StopReason::LimitTurns;
        }
        if ($this->totalTokens !== null && $invocation->usage->totalTokens() >= $this->totalTokens) {
            return StopReason::LimitTotalTokens;
        }
        if ($this->outputTokens !== null && $invocation->usage->outputTokens >= $this->outputTokens) {
            return StopReason::LimitOutputTokens;
        }

        return null;
    }
}
