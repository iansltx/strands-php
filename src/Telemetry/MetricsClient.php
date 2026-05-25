<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final class MetricsClient
{
    public const STRANDS_EVENT_LOOP_CYCLE_COUNT = "strands.event_loop.cycle_count";
    public const STRANDS_EVENT_LOOP_START_CYCLE = "strands.event_loop.start_cycle";
    public const STRANDS_EVENT_LOOP_END_CYCLE = "strands.event_loop.end_cycle";
    public const STRANDS_TOOL_CALL_COUNT = "strands.tool.call_count";
    public const STRANDS_TOOL_SUCCESS_COUNT = "strands.tool.success_count";
    public const STRANDS_TOOL_ERROR_COUNT = "strands.tool.error_count";
    public const STRANDS_EVENT_LOOP_LATENCY = "strands.event_loop.latency";
    public const STRANDS_TOOL_DURATION = "strands.tool.duration";
    public const STRANDS_EVENT_LOOP_CYCLE_DURATION = "strands.event_loop.cycle_duration";
    public const STRANDS_EVENT_LOOP_INPUT_TOKENS = "strands.event_loop.input.tokens";
    public const STRANDS_EVENT_LOOP_OUTPUT_TOKENS = "strands.event_loop.output.tokens";
    public const STRANDS_EVENT_LOOP_CACHE_READ_INPUT_TOKENS = "strands.event_loop.cache_read.input.tokens";
    public const STRANDS_EVENT_LOOP_CACHE_WRITE_INPUT_TOKENS = "strands.event_loop.cache_write.input.tokens";
    public const STRANDS_MODEL_TIME_TO_FIRST_TOKEN = "strands.model.time_to_first_token";

    private static ?self $instance = null;

    private Meter $meter;

    public MetricInstrument $eventLoopCycleCount;
    public MetricInstrument $eventLoopStartCycle;
    public MetricInstrument $eventLoopEndCycle;
    public MetricInstrument $eventLoopCycleDuration;
    public MetricInstrument $eventLoopLatency;
    public MetricInstrument $eventLoopInputTokens;
    public MetricInstrument $eventLoopOutputTokens;
    public MetricInstrument $eventLoopCacheReadInputTokens;
    public MetricInstrument $eventLoopCacheWriteInputTokens;
    public MetricInstrument $modelTimeToFirstToken;
    public MetricInstrument $toolCallCount;
    public MetricInstrument $toolSuccessCount;
    public MetricInstrument $toolErrorCount;
    public MetricInstrument $toolDuration;

    public function __construct(?Meter $meter = null)
    {
        $this->meter = $meter ?? new InMemoryMeter();
        $this->createInstruments();
    }

    public static function instance(?Meter $meter = null): self
    {
        if (self::$instance === null) {
            self::$instance = new self($meter);
        } elseif ($meter !== null && self::$instance->meter !== $meter) {
            self::$instance = new self($meter);
        }

        return self::$instance;
    }

    public static function reset(?Meter $meter = null): self
    {
        self::$instance = new self($meter);

        return self::$instance;
    }

    public function meter(): Meter
    {
        return $this->meter;
    }

    public function __get(string $name): MetricInstrument
    {
        return match ($name) {
            "event_loop_cycle_count" => $this->eventLoopCycleCount,
            "event_loop_start_cycle" => $this->eventLoopStartCycle,
            "event_loop_end_cycle" => $this->eventLoopEndCycle,
            "event_loop_cycle_duration" => $this->eventLoopCycleDuration,
            "event_loop_latency" => $this->eventLoopLatency,
            "event_loop_input_tokens" => $this->eventLoopInputTokens,
            "event_loop_output_tokens" => $this->eventLoopOutputTokens,
            "event_loop_cache_read_input_tokens"
                => $this->eventLoopCacheReadInputTokens,
            "event_loop_cache_write_input_tokens"
                => $this->eventLoopCacheWriteInputTokens,
            "model_time_to_first_token" => $this->modelTimeToFirstToken,
            "tool_call_count" => $this->toolCallCount,
            "tool_success_count" => $this->toolSuccessCount,
            "tool_error_count" => $this->toolErrorCount,
            "tool_duration" => $this->toolDuration,
            default => throw new \OutOfBoundsException(
                sprintf('Unknown metric instrument "%s".', $name),
            ),
        };
    }

    private function createInstruments(): void
    {
        $this->eventLoopCycleCount = $this->counter(
            self::STRANDS_EVENT_LOOP_CYCLE_COUNT,
        );
        $this->eventLoopStartCycle = $this->counter(
            self::STRANDS_EVENT_LOOP_START_CYCLE,
        );
        $this->eventLoopEndCycle = $this->counter(
            self::STRANDS_EVENT_LOOP_END_CYCLE,
        );
        $this->eventLoopCycleDuration = $this->histogram(
            self::STRANDS_EVENT_LOOP_CYCLE_DURATION,
        );
        $this->eventLoopLatency = $this->histogram(
            self::STRANDS_EVENT_LOOP_LATENCY,
        );
        $this->eventLoopInputTokens = $this->histogram(
            self::STRANDS_EVENT_LOOP_INPUT_TOKENS,
        );
        $this->eventLoopOutputTokens = $this->histogram(
            self::STRANDS_EVENT_LOOP_OUTPUT_TOKENS,
        );
        $this->eventLoopCacheReadInputTokens = $this->histogram(
            self::STRANDS_EVENT_LOOP_CACHE_READ_INPUT_TOKENS,
        );
        $this->eventLoopCacheWriteInputTokens = $this->histogram(
            self::STRANDS_EVENT_LOOP_CACHE_WRITE_INPUT_TOKENS,
        );
        $this->modelTimeToFirstToken = $this->histogram(
            self::STRANDS_MODEL_TIME_TO_FIRST_TOKEN,
        );
        $this->toolCallCount = $this->counter(self::STRANDS_TOOL_CALL_COUNT);
        $this->toolSuccessCount = $this->counter(
            self::STRANDS_TOOL_SUCCESS_COUNT,
        );
        $this->toolErrorCount = $this->counter(self::STRANDS_TOOL_ERROR_COUNT);
        $this->toolDuration = $this->histogram(self::STRANDS_TOOL_DURATION);
    }

    private function counter(string $name): MetricInstrument
    {
        return new MetricInstrument($this->meter, MetricKind::Counter, $name);
    }

    private function histogram(string $name): MetricInstrument
    {
        return new MetricInstrument($this->meter, MetricKind::Histogram, $name);
    }
}
