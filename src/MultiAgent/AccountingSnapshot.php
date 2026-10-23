<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\Agent;
use Strands\Agent\AgentResult;
use Strands\Models\Metrics;
use Strands\Models\Usage;

/** Immutable counters, independent of the mutable lifetime metrics on AgentResult. */
final readonly class AccountingSnapshot
{
    public function __construct(
        public Usage $usage = new Usage(),
        public Metrics $metrics = new Metrics(0.0),
        public int $executionCount = 0,
        public int $executionTime = 0,
    ) {
    }

    public static function before(Agent|MultiAgentOrchestrator $executor): self
    {
        return $executor instanceof Agent
            ? new self($executor->eventLoopMetrics()->accumulatedUsage, $executor->eventLoopMetrics()->accumulatedMetrics)
            : new self();
    }

    public static function fromResult(AgentResult|MultiAgentRunResult $result, self $before): self
    {
        if ($result instanceof MultiAgentAccounting) {
            return new self(
                $result->accumulatedUsage(),
                $result->accumulatedMetrics(),
                $result->executionCount(),
                $result->executionTime(),
            );
        }
        if (!$result instanceof AgentResult) {
            return new self();
        }

        $usage = $result->metrics->accumulatedUsage;
        return new self(
            new Usage(
                inputTokens: $usage->inputTokens - $before->usage->inputTokens,
                outputTokens: $usage->outputTokens - $before->usage->outputTokens,
                cacheReadInputTokens: $usage->cacheReadInputTokens === null
                    ? null : $usage->cacheReadInputTokens - ($before->usage->cacheReadInputTokens ?? 0),
                cacheWriteInputTokens: $usage->cacheWriteInputTokens === null
                    ? null : $usage->cacheWriteInputTokens - ($before->usage->cacheWriteInputTokens ?? 0),
                providerTotalTokens: $usage->totalTokens() - $before->usage->totalTokens(),
            ),
            new Metrics($result->metrics->accumulatedMetrics->latencyMs - $before->metrics->latencyMs),
            // Upstream counts executor invocations, not model/tool-loop cycles.
            1,
        );
    }

    /** @param array<string, mixed>|null $payload */
    public static function fromArray(?array $payload): self
    {
        return new self(
            Usage::fromArray(self::map($payload['accumulatedUsage'] ?? [])),
            ExecutionSupport::metricsFromArray(self::map($payload['accumulatedMetrics'] ?? [])),
            (int) ($payload['executionCount'] ?? 0),
            (int) ($payload['executionTime'] ?? 0),
        );
    }

    public function plus(self $other): self
    {
        return new self(
            $this->usage->plus($other->usage),
            new Metrics($this->metrics->latencyMs + $other->metrics->latencyMs),
            $this->executionCount + $other->executionCount,
            // Orchestrator wall time is committed separately, not summed from children.
            $this->executionTime,
        );
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
