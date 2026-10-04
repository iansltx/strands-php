<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Memory\AggregateMemoryException;
use Strands\Memory\MemoryEntry;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\MemorySpans;
use Strands\Telemetry\Span;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryContext;

/**
 * Parity for upstream d9b90614: memory span lifecycle (memory.search, memory.add,
 * memory.inject, memory.extract) with upstream attribute names. Queries, writes, and
 * results are recorded verbatim under the promoted `content` key, mirroring the upstream
 * span-attributes-only promotion; per-store failures still end the span without an error.
 *
 * @see https://github.com/strands-agents/harness-sdk/pull/2858 d9b90614
 */
final class UpstreamTelemetryMemorySpansTest extends TestCase
{
    public function testSearchSpanStartAttributes(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();

        $span = $spans->startMemorySearchSpan('dark mode preference', ['personal', 'team'], 5);
        $spans->endMemorySearchSpan($span, [], 0, new \RuntimeException('end for assertion'));

        $record = $tracer->spans()[0];
        self::assertSame('memory.search', $record->attributes['gen_ai.operation.name']);
        self::assertSame('["personal","team"]', $record->attributes['memory.store.names']);
        self::assertSame(2, $record->attributes['memory.store.count']);
        self::assertSame(5, $record->attributes['memory.max_search_results']);
        self::assertSame('dark mode preference', $record->attributes['content']);
    }

    public function testSearchSpanWithoutLimitsOmitsOptionalAttributesAndMergesCustomTraceAttributes(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();

        $span = $spans->startMemorySearchSpan('q', ['personal'], customTraceAttributes: ['session_id' => 'abc']);
        $spans->endMemorySearchSpan($span, [], 0, new \RuntimeException('end for assertion'));

        $attributes = $tracer->spans()[0]->attributes;
        self::assertArrayNotHasKey('memory.max_search_results', $attributes);
        self::assertSame(1, $attributes['memory.store.count']);
        self::assertSame('abc', $attributes['session_id']);
    }

    public function testEndSearchSpanRecordsResultAndFailureCountsAndEntries(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemorySearchSpan('q', ['personal']);

        $spans->endMemorySearchSpan(
            $span,
            [new MemoryEntry('user prefers dark mode', 'personal', ['score' => 0.9])],
            1,
        );

        $record = $tracer->spans()[0];
        self::assertSame(1, $record->attributes['memory.result.count']);
        self::assertSame(1, $record->attributes['memory.store.failure_count']);
        self::assertSame(
            '[{"content":"user prefers dark mode","store_name":"personal","metadata":{"score":0.9}}]',
            $record->attributes['content'],
        );
        self::assertSame([], $record->exceptions);
    }

    public function testEndSearchSpanAcceptsArrayRows(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemorySearchSpan('q', ['personal']);

        $spans->endMemorySearchSpan($span, [['content' => 'hit', 'store_name' => 'personal']]);

        $record = $tracer->spans()[0];
        self::assertSame(1, $record->attributes['memory.result.count']);
        self::assertSame(
            '[{"content":"hit","store_name":"personal","metadata":null}]',
            $record->attributes['content'],
        );
    }

    public function testEndSearchSpanWithErrorRecordsExceptionAndSkipsResults(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemorySearchSpan('q', ['personal']);
        $error = new \RuntimeException("store 'missing' not found");

        $spans->endMemorySearchSpan($span, [], 0, $error);

        $record = $tracer->spans()[0];
        self::assertSame(0, $record->attributes['memory.result.count']);
        // The results event is skipped on error, so the query recorded at start remains intact.
        self::assertSame('q', $record->attributes['content']);
        self::assertSame(0, $record->attributes['memory.store.failure_count']);
        self::assertCount(1, $record->exceptions);
        self::assertSame("store 'missing' not found", $record->exceptions[0]->message);
    }

    public function testEndSearchSpanOnEndedSpanIsNoOp(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemorySearchSpan('q', ['personal']);
        $span->end();

        $spans->endMemorySearchSpan($span, [new MemoryEntry('late')], 0);

        self::assertSame(1, count($tracer->spans()));
        self::assertArrayNotHasKey('memory.result.count', $tracer->spans()[0]->attributes);
    }

    public function testNullSpanEndsAreNoOps(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();

        $spans->endMemorySearchSpan(null, [new MemoryEntry('late')]);
        $spans->endMemoryAddSpan(null);
        $spans->endMemoryInjectSpan(null, false);
        $spans->endMemoryExtractSpan(null);

        self::assertCount(0, $tracer->spans());
    }

    public function testAddSpanLifecycle(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemoryAddSpan('remember dark mode', ['personal']);

        self::assertCount(0, $tracer->spans(), 'span record only appears once ended');
        $spans->endMemoryAddSpan($span);

        $record = $tracer->spans()[0];
        self::assertSame('["personal"]', $record->attributes['memory.store.names']);
        self::assertSame(1, $record->attributes['memory.store.count']);
        self::assertSame('remember dark mode', $record->attributes['content']);
        self::assertSame(0, $record->attributes['memory.store.failure_count']);
    }

    public function testEndAddSpanWithFailureRecordsAggregateError(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemoryAddSpan('remember', ['personal']);
        $error = new AggregateMemoryException([new \RuntimeException('disk full')]);

        $spans->endMemoryAddSpan($span, 1, $error);

        $record = $tracer->spans()[0];
        self::assertSame(1, $record->attributes['memory.store.failure_count']);
        self::assertCount(1, $record->exceptions);
    }

    public function testInjectSpanLifecycle(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemoryInjectSpan(5);

        $spans->endMemoryInjectSpan($span, true, 3);

        $record = $tracer->spans()[0];
        self::assertSame(5, $record->attributes['memory.max_entries']);
        self::assertTrue($record->attributes['memory.injected']);
        self::assertSame(3, $record->attributes['memory.entry.count']);
        self::assertArrayNotHasKey('memory.inject.format_error', $record->attributes);
    }

    public function testInjectSpanWithoutMaxEntriesOmitsAttribute(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemoryInjectSpan();

        self::assertCount(0, $tracer->spans());
        $spans->endMemoryInjectSpan($span, false);

        $record = $tracer->spans()[0];
        self::assertArrayNotHasKey('memory.max_entries', $record->attributes);
        self::assertFalse($record->attributes['memory.injected']);
        self::assertSame(0, $record->attributes['memory.entry.count']);
    }

    public function testInjectSpanFormatErrorFailsOpen(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemoryInjectSpan();

        $spans->endMemoryInjectSpan($span, false, 0, true);

        $record = $tracer->spans()[0];
        self::assertTrue($record->attributes['memory.inject.format_error']);
        self::assertFalse($record->attributes['memory.injected']);
        self::assertSame([], $record->exceptions);
    }

    public function testExtractSpanStartAttributesAndParentIds(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $context = new TelemetryContext('abcdef0123456789abcdef0123456789', 'abcdef0123456789');

        $span = $spans->startMemoryExtractSpan('personal', 2, 1, 'ModelExtractor', $context);
        $spans->endMemoryExtractSpan($span);

        $record = $tracer->spans()[0];
        self::assertSame('memory.extract', $record->attributes['gen_ai.operation.name']);
        self::assertSame('personal', $record->attributes['memory.store.name']);
        self::assertSame(2, $record->attributes['memory.message.count']);
        self::assertSame(1, $record->attributes['memory.message.filtered_count']);
        self::assertSame('ModelExtractor', $record->attributes['memory.extractor']);
        self::assertSame('abcdef0123456789abcdef0123456789', $record->attributes['memory.parent.trace_id']);
        self::assertSame('abcdef0123456789', $record->attributes['memory.parent.span_id']);
    }

    public function testExtractSpanSkipsInvalidSpanContextAndOptionalFields(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();

        $span = $spans->startMemoryExtractSpan('personal', 1);
        $spans->endMemoryExtractSpan($span);

        $record = $tracer->spans()[0];
        self::assertArrayNotHasKey('memory.parent.trace_id', $record->attributes);
        self::assertArrayNotHasKey('memory.extractor', $record->attributes);
        self::assertSame('personal', $record->attributes['memory.store.name']);
        self::assertSame(0, $record->attributes['memory.message.filtered_count']);
    }

    public function testEndExtractSpanRecordsEntryCountOrError(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemoryExtractSpan('personal', 2);

        $spans->endMemoryExtractSpan($span, 3);

        $record = $tracer->spans()[0];
        self::assertSame(3, $record->attributes['memory.entry.count']);
        self::assertSame([], $record->exceptions);

        $second = $spans->startMemoryExtractSpan('personal', 2);
        $spans->endMemoryExtractSpan($second, error: new \RuntimeException('save failed'));

        $record = $tracer->spans()[1];
        self::assertArrayNotHasKey('memory.entry.count', $record->attributes);
        self::assertCount(1, $record->exceptions);
        self::assertSame('save failed', $record->exceptions[0]->message);
    }

    public function testSearchEntriesRejectForeignItems(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemorySearchSpan('q', ['personal']);

        $this->expectException(\InvalidArgumentException::class);
        /** @var mixed $foreign */
        $foreign = [new \stdClass()];
        $spans->endMemorySearchSpan($span, $foreign, 0);
    }

    public function testSpanObjectsRemainOpenUntilEnded(): void
    {
        [$spans, $tracer] = self::memoryTelemetry();
        $span = $spans->startMemoryExtractSpan('personal', 1);

        self::assertInstanceOf(Span::class, $span);
        self::assertFalse($span->isEnded());
        $spans->endMemoryExtractSpan($span);
        self::assertTrue($span->isEnded());
    }

    /** @return array{MemorySpans, InMemoryTracer} */
    private static function memoryTelemetry(): array
    {
        $tracer = new InMemoryTracer();

        return [
            new MemorySpans(new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter())),
            $tracer,
        ];
    }
}
