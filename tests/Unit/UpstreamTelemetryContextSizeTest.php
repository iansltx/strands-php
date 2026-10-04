<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Messages\Message;
use Strands\Models\Usage;
use Strands\Telemetry\EventLoopMetrics;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\MetricsClient;
use Strands\Telemetry\TelemetryUsage;
use Strands\Telemetry\Trace;
use Strands\Messages\ToolUseBlock;

/**
 * Parity for upstream a6c2e5e8 (count cached tokens in context size; regression #3546) and
 * 531d526a (interrupted tool calls record metrics with an optional message).
 *
 * Upstream classifies providers via the reported totalTokens: when
 * inputTokens + outputTokens == totalTokens the cache is already inside inputTokens
 * (subset convention); otherwise the cache counters are added on top (disjoint
 * convention). PHP providers currently fold cache tokens into inputTokens at the adapter
 * (subset convention), so the provider-reported total is unknown and the helper treats
 * usage as subset; the disjoint branch activates once Usage carries provider totals.
 *
 * @see https://github.com/strands-agents/harness-sdk/pull/3886 a6c2e5e8
 * @see https://github.com/strands-agents/harness-sdk/pull/3031 531d526a
 */
final class UpstreamTelemetryContextSizeTest extends TestCase
{
    public function testTotalPromptTokensCountsDisjointCacheTokens(): void
    {
        // Disjoint (Bedrock/Anthropic): cache reads add to inputTokens (input + output != total).
        self::assertSame(
            5858,
            TelemetryUsage::totalPromptTokens(
                new Usage(10, 4, 5848, null),
                5862,
            ),
        );
    }

    public function testTotalPromptTokensDoesNotDoubleCountSubsetCacheTokens(): void
    {
        // Subset (OpenAI/Gemini): cache reads sit inside inputTokens (input + output == total).
        self::assertSame(
            12936,
            TelemetryUsage::totalPromptTokens(
                new Usage(12936, 10, 6457, null),
                12946,
            ),
        );
    }

    public function testTotalPromptTokensAddsCacheReadsAndWritesWhenDisjoint(): void
    {
        self::assertSame(
            95,
            TelemetryUsage::totalPromptTokens(
                new Usage(10, 5, 60, 25),
                100,
            ),
        );
    }

    public function testTotalPromptTokensCollapsesToInputTokensWithoutCache(): void
    {
        self::assertSame(100, TelemetryUsage::totalPromptTokens(new Usage(100, 50), 150));
    }

    public function testTotalPromptTokensUndercountsWhenTotalsExcludeSeparateCacheCounter(): void
    {
        // Upstream #3546 known limitation: a provider reporting cache as a separate counter
        // while computing totalTokens as input + output is arithmetically indistinguishable
        // from a subset provider, so the cache read is dropped. Guarded intentionally.
        self::assertSame(
            10,
            TelemetryUsage::totalPromptTokens(
                new Usage(10, 4, 5848, null),
                14,
            ),
        );
    }

    public function testTotalPromptTokensTreatsUnknownTotalsAsSubset(): void
    {
        self::assertSame(10, TelemetryUsage::totalPromptTokens(new Usage(10, 4, 5848, null)));
        self::assertSame(12, TelemetryUsage::totalPromptTokens(new Usage(12, 3, 5, 7)));
    }

    public function testUsageRecordStampsTotalPromptAsInputTokens(): void
    {
        $tracer = new InMemoryTracer();
        $span = $tracer->startSpan('chat');

        TelemetryUsage::record($span, new Usage(12, 3, 5, 7));
        $span->end();

        $attributes = $tracer->spans()[0]->attributes;
        self::assertSame(12, $attributes['gen_ai.usage.input_tokens']);
        self::assertSame(3, $attributes['gen_ai.usage.output_tokens']);
        self::assertSame(5, $attributes['gen_ai.usage.cache_read.input_tokens']);
        self::assertSame(7, $attributes['gen_ai.usage.cache_creation.input_tokens']);
    }

    public function testLatestAndProjectedContextSizeCountFoldedCacheTokens(): void
    {
        // PHP adapters fold cache tokens into inputTokens (AnthropicModel), so a disjoint
        // provider's cache read still reaches the context size through its input tokens.
        $metrics = self::metrics();
        $metrics->startCycle([]);
        $metrics->updateUsage(new Usage(10 + 5848, 4, 5848));

        self::assertSame(5858, $metrics->latestContextSize());
        self::assertSame(5862, $metrics->projectedContextSize());
    }

    public function testLatestAndProjectedContextSizeDoNotDoubleCountSubsetCache(): void
    {
        $metrics = self::metrics();
        $metrics->startCycle([]);
        $metrics->updateUsage(new Usage(12936, 10, 6457));

        self::assertSame(12936, $metrics->latestContextSize());
        self::assertSame(12946, $metrics->projectedContextSize());
    }

    public function testContextSizeWithoutInvocationsIsNull(): void
    {
        $metrics = self::metrics();

        self::assertNull($metrics->latestContextSize());
        self::assertNull($metrics->projectedContextSize());
    }

    public function testAddToolUsageRecordsMetricsWithoutMessageOnInterrupt(): void
    {
        $metrics = self::metrics();
        $trace = new Trace('interrupted tool call');

        $metrics->addToolUsage(new ToolUseBlock('interrupt_tool', 'call-1', []), 1.5, $trace, false);

        self::assertNull($trace->message);
        self::assertSame(1.5, $this->durationRecord($metrics));
        self::assertCount(1, array_values(array_filter(
            $metrics->getSummary()['tool_usage'],
            static fn(array $tool): bool => ($tool['execution_stats']['error_count'] ?? 0) === 1,
        )));

        $secondTrace = new Trace('successful tool call');
        $metrics->addToolUsage(
            new ToolUseBlock('plain_tool', 'call-2', []),
            1.0,
            $secondTrace,
            true,
            Message::user('tool output'),
        );
        self::assertInstanceOf(Message::class, $secondTrace->message);
    }

    private function durationRecord(EventLoopMetrics $metrics): float
    {
        $meter = $metrics->metricsClient()->meter();
        assert($meter instanceof InMemoryMeter);

        foreach ($meter->measurements() as $measurement) {
            if ($measurement->name === 'strands.tool.duration') {
                return (float) $measurement->value;
            }
        }

        self::fail('Tool duration metric was not recorded.');
    }

    private static function metrics(): EventLoopMetrics
    {
        return new EventLoopMetrics(
            new MetricsClient(new InMemoryMeter()),
            static fn(): float => 1638360000.0,
        );
    }
}
