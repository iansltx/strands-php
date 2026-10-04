<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Messages\Message;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Metrics;
use Strands\Models\Usage;

final class EventLoopMetrics implements \JsonSerializable
{
    private const int MAX_AGENT_INVOCATIONS = 50;

    public int $cycleCount = 0;

    /** @var array<string, ToolMetrics> */
    public array $toolMetrics = [];

    /** @var list<float> */
    public array $cycleDurations = [];

    /** @var list<AgentInvocation> */
    public array $agentInvocations = [];

    /** @var list<Trace> */
    public array $traces = [];

    public Usage $accumulatedUsage;
    public Metrics $accumulatedMetrics;

    private MetricsClient $metricsClient;

    /** @var \Closure(): (float|int) */
    private \Closure $clock;

    /** @param callable|null $clock */
    public function __construct(
        ?MetricsClient $metricsClient = null,
        ?callable $clock = null,
    ) {
        $this->metricsClient = $metricsClient ?? MetricsClient::instance();
        $this->clock = \Closure::fromCallable(
            $clock ?? static fn(): float => microtime(true),
        );
        $this->accumulatedUsage = new Usage();
        $this->accumulatedMetrics = new Metrics(0.0);
    }

    public function latestContextSize(): ?int
    {
        $invocation = $this->latestAgentInvocation();
        if (
            !$invocation instanceof AgentInvocation ||
            $invocation->cycles === []
        ) {
            return null;
        }

        return TelemetryUsage::totalPromptTokens(
            $invocation->cycles[count($invocation->cycles) - 1]->usage,
        );
    }

    public function projectedContextSize(): ?int
    {
        $invocation = $this->latestAgentInvocation();
        if (
            !$invocation instanceof AgentInvocation ||
            $invocation->cycles === []
        ) {
            return null;
        }

        $usage = $invocation->cycles[count($invocation->cycles) - 1]->usage;

        return TelemetryUsage::totalPromptTokens($usage) + $usage->outputTokens;
    }

    public function metricsClient(): MetricsClient
    {
        return $this->metricsClient;
    }

    public function latestAgentInvocation(): ?AgentInvocation
    {
        if ($this->agentInvocations === []) {
            return null;
        }

        return $this->agentInvocations[count($this->agentInvocations) - 1];
    }

    /**
     * @param array<string, bool|int|float|string|null> $attributes
     * @return array{0: float, 1: Trace}
     */
    public function startCycle(array $attributes): array
    {
        /** @var array<string, bool|int|float|string|null> $attributes */
        $this->metricsClient->eventLoopCycleCount->add(1, $attributes);
        $this->metricsClient->eventLoopStartCycle->add(1, $attributes);
        $this->cycleCount++;

        $eventLoopCycleId = isset($attributes["event_loop_cycle_id"])
            ? (string) $attributes["event_loop_cycle_id"]
            : sprintf("cycle-%d", $this->cycleCount);
        $startTime = $this->now();
        $cycleTrace = new Trace(
            sprintf("Cycle %d", $this->cycleCount),
            startTime: $startTime,
            id: $eventLoopCycleId,
        );
        $this->traces[] = $cycleTrace;

        $invocation = $this->ensureLatestAgentInvocation();
        $invocation->cycles[] = new EventLoopCycleMetric($eventLoopCycleId);

        return [$startTime, $cycleTrace];
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function endCycle(
        float $startTime,
        Trace $cycleTrace,
        array $attributes = [],
    ): void {
        $this->metricsClient->eventLoopEndCycle->add(1, $attributes);
        $endTime = $this->now();
        $duration = $endTime - $startTime;
        $this->metricsClient->eventLoopCycleDuration->record(
            $duration,
            $attributes,
        );
        $this->cycleDurations[] = $duration;
        $cycleTrace->end($endTime);
    }

    public function addToolUsage(
        ToolUseBlock $tool,
        float $duration,
        Trace $toolTrace,
        bool $success,
        ?Message $message = null,
    ): void {
        $toolData = [
            "name" => $tool->name,
            "toolUseId" => $tool->toolUseId,
            "input" => $tool->input,
        ];
        $attributes = [
            "tool_name" => $tool->name,
            "tool_use_id" => $tool->toolUseId,
        ];

        $toolTrace->metadata = array_replace($toolTrace->metadata, [
            "toolUseId" => $tool->toolUseId,
            "tool_name" => $tool->name,
        ]);
        $toolTrace->rawName = sprintf("%s - %s", $tool->name, $tool->toolUseId);
        if ($message !== null) {
            // Interrupted calls end without a tool result message; the trace keeps its
            // prior state, mirroring upstream EventLoopMetrics.add_tool_usage(message=None).
            $toolTrace->addMessage($message);
        }

        $metrics =
            $this->toolMetrics[$tool->name] ?? new ToolMetrics($toolData);
        $metrics->addCall(
            $toolData,
            $duration,
            $success,
            $this->metricsClient,
            $attributes,
        );
        $this->toolMetrics[$tool->name] = $metrics;
        $cycleTrace = $this->traces[count($this->traces) - 1] ?? null;
        if ($cycleTrace instanceof Trace) {
            $cycleTrace->addChild($toolTrace);
        } else {
            $this->traces[] = $toolTrace;
        }
        $toolTrace->end($toolTrace->startTime + $duration);
    }

    public function updateUsage(Usage $usage): void
    {
        $this->metricsClient->eventLoopInputTokens->record($usage->inputTokens);
        $this->metricsClient->eventLoopOutputTokens->record(
            $usage->outputTokens,
        );

        if ($usage->cacheReadInputTokens !== null) {
            $this->metricsClient->eventLoopCacheReadInputTokens->record(
                $usage->cacheReadInputTokens,
            );
        }
        if ($usage->cacheWriteInputTokens !== null) {
            $this->metricsClient->eventLoopCacheWriteInputTokens->record(
                $usage->cacheWriteInputTokens,
            );
        }

        $this->accumulatedUsage = $this->accumulateUsage(
            $this->accumulatedUsage,
            $usage,
        );

        $invocation = $this->ensureLatestAgentInvocation();
        $invocation->usage = $this->accumulateUsage($invocation->usage, $usage);

        if ($invocation->cycles !== []) {
            $cycle = $invocation->cycles[count($invocation->cycles) - 1];
            $cycle->usage = $this->accumulateUsage($cycle->usage, $usage);
        }
    }

    public function resetUsageMetrics(): void
    {
        $this->agentInvocations[] = new AgentInvocation();

        $overflow =
            count($this->agentInvocations) - self::MAX_AGENT_INVOCATIONS;
        if ($overflow > 0) {
            array_splice($this->agentInvocations, 0, $overflow);
        }
    }

    public function updateMetrics(Metrics $metrics): void
    {
        $this->metricsClient->eventLoopLatency->record($metrics->latencyMs);
        $this->accumulatedMetrics = new Metrics(
            $this->accumulatedMetrics->latencyMs + $metrics->latencyMs,
        );
    }

    /** @return array<string, mixed> */
    public function getSummary(): array
    {
        $totalDuration = array_sum($this->cycleDurations);

        return [
            "total_cycles" => $this->cycleCount,
            "total_duration" => $totalDuration,
            "average_cycle_time" =>
                $this->cycleCount > 0
                    ? $totalDuration / $this->cycleCount
                    : 0.0,
            "tool_usage" => array_map(
                static fn(ToolMetrics $metrics): array => $metrics->toArray(),
                $this->toolMetrics,
            ),
            "traces" => array_map(
                static fn(Trace $trace): array => $trace->toArray(),
                $this->traces,
            ),
            "accumulated_usage" => $this->accumulatedUsage->toArray(),
            "accumulated_metrics" => $this->accumulatedMetrics->toArray(),
            "agent_invocations" => array_map(
                static fn(
                    AgentInvocation $invocation,
                ): array => $invocation->toArray(),
                $this->agentInvocations,
            ),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->getSummary();
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function now(): float
    {
        $clock = $this->clock;

        return (float) $clock();
    }

    private function ensureLatestAgentInvocation(): AgentInvocation
    {
        $invocation = $this->latestAgentInvocation();
        if (!$invocation instanceof AgentInvocation) {
            $this->resetUsageMetrics();
            $invocation = $this->latestAgentInvocation();
        }

        if (!$invocation instanceof AgentInvocation) {
            throw new \LogicException(
                "Unable to initialize agent invocation metrics.",
            );
        }

        return $invocation;
    }

    private function accumulateUsage(Usage $target, Usage $source): Usage
    {
        return new Usage(
            inputTokens: $target->inputTokens + $source->inputTokens,
            outputTokens: $target->outputTokens + $source->outputTokens,
            cacheReadInputTokens: $this->accumulateNullableInt(
                $target->cacheReadInputTokens,
                $source->cacheReadInputTokens,
            ),
            cacheWriteInputTokens: $this->accumulateNullableInt(
                $target->cacheWriteInputTokens,
                $source->cacheWriteInputTokens,
            ),
        );
    }

    private function accumulateNullableInt(?int $target, ?int $source): ?int
    {
        if ($target === null && $source === null) {
            return null;
        }

        return ($target ?? 0) + ($source ?? 0);
    }
}
