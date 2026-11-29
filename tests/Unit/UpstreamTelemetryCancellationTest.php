<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationToken;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\HookRegistry;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\StreamOptions;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\Span;
use Strands\Telemetry\SpanCancellation;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryHooks;
use Strands\Telemetry\TelemetryModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\FlakyStreamingModel;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

/**
 * Parity for upstream ed05dcff: spans closed on cancellation end without being marked as
 * errors, carrying strands.cancellation.type and gen_ai.event.end_time, and are always
 * closed even when attribute writes fail.
 *
 * @see https://github.com/strands-agents/harness-sdk/pull/4013 ed05dcff
 */
final class UpstreamTelemetryCancellationTest extends TestCase
{
    public function testEndSpanWithCancellationStampsTypeAndRecordsNoError(): void
    {
        $tracer = new InMemoryTracer();
        $span = $tracer->startSpan('invoke_agent');

        SpanCancellation::endWithCancellation($span, 'CancellationToken');

        $record = $tracer->spans()[0];
        self::assertSame('CancellationToken', $record->attributes['strands.cancellation.type']);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/',
            (string) $record->attributes['gen_ai.event.end_time'],
        );
        self::assertSame([], $record->exceptions);
        self::assertTrue($record->endedAt !== null);
    }

    public function testEndSpanWithCancellationOnEndedSpanIsNoOp(): void
    {
        $tracer = new InMemoryTracer();
        $span = $tracer->startSpan('invoke_agent');
        $span->end();
        $before = $tracer->spans()[0];

        SpanCancellation::endWithCancellation($span, 'CancellationToken');

        $record = $tracer->spans()[0];
        self::assertSame($before->endedAt, $record->endedAt);
        self::assertArrayNotHasKey('strands.cancellation.type', $record->attributes);
    }

    public function testEndSpanWithCancellationEndsSpanDespiteAttributeFailure(): void
    {
        $tracker = new \stdClass();
        $tracker->ended = false;
        $span = new class ($tracker) implements Span {
            public function __construct(private readonly \stdClass $tracker)
            {
            }

            public function name(): string
            {
                return 'stub';
            }

            public function setAttribute(string $key, bool|int|float|string|null $value): void
            {
                unset($key, $value);

                throw new \RuntimeException('attribute write failed');
            }

            public function recordException(\Throwable $exception): void
            {
                unset($exception);
            }

            public function end(): void
            {
                $this->tracker->ended = true;
            }

            public function isEnded(): bool
            {
                return $this->tracker->ended;
            }
        };

        SpanCancellation::endWithCancellation($span, 'CancelledError');

        self::assertTrue($tracker->ended);
    }

    public function testCancelledInvocationStampsAgentSpanWithoutError(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter());
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::toolUse('cancelme', 'call-1', '[]')]),
            tools: [
                FunctionTool::fromCallable(
                    static function (ToolContext $context): string {
                        $context->agent->cancel();

                        return 'cancel requested';
                    },
                    'cancelme',
                ),
            ],
            plugins: [$telemetry->plugin()],
        ));

        $result = $agent->invoke('hi');

        self::assertSame(StopReason::Cancelled, $result->stopReason);
        $records = $tracer->spans();
        $agentSpans = array_values(
            array_filter($records, static fn($span): bool => $span->name === 'invoke_agent'),
        );
        self::assertCount(1, $agentSpans);
        self::assertSame('CancellationToken', $agentSpans[0]->attributes['strands.cancellation.type']);
        self::assertArrayHasKey('gen_ai.event.end_time', $agentSpans[0]->attributes);
        self::assertSame([], $agentSpans[0]->exceptions);
        self::assertSame(['model.stream', 'chat', 'execute_tool', 'execute_event_loop_cycle', 'invoke_agent'], array_map(
            static fn($span): string => $span->name,
            $records,
        ));
    }

    public function testNormalInvocationDoesNotStampCancellation(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter());
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('done')]),
            plugins: [$telemetry->plugin()],
        ));

        $agent->invoke('hi');

        $records = $tracer->spans();
        $agentSpans = array_values(
            array_filter($records, static fn($span): bool => $span->name === 'invoke_agent'),
        );
        self::assertCount(1, $agentSpans);
        self::assertArrayNotHasKey('strands.cancellation.type', $agentSpans[0]->attributes);
        self::assertSame([], $agentSpans[0]->exceptions);
    }

    public function testAbandonedModelStreamWithCancelledSignalStampsCancellation(): void
    {
        $tracer = new InMemoryTracer();
        $model = new TelemetryModel(
            new ScriptedModel([Events::text('a'), Events::text('b')]),
            new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()),
        );
        $token = new CancellationToken();
        $generator = $model->stream([Message::user('hi')], new StreamOptions(cancellationSignal: $token));
        assert($generator instanceof \Generator);

        $generator->current();
        $token->cancel();
        unset($generator);

        $record = $tracer->spans()[0];
        self::assertSame('model.stream', $record->name);
        self::assertSame('CancellationToken', $record->attributes['strands.cancellation.type']);
        self::assertSame([], $record->exceptions);
    }

    public function testAbandonedModelStreamWithoutSignalEndsQuietly(): void
    {
        $tracer = new InMemoryTracer();
        $model = new TelemetryModel(
            new ScriptedModel([Events::text('a'), Events::text('b')]),
            new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()),
        );
        $generator = $model->stream([Message::user('hi')]);
        assert($generator instanceof \Generator);

        $generator->current();
        unset($generator);

        $record = $tracer->spans()[0];
        self::assertSame('model.stream', $record->name);
        self::assertArrayNotHasKey('strands.cancellation.type', $record->attributes);
    }

    public function testModelThrowWhileCancelledEndsWithoutExceptionRecorded(): void
    {
        $tracer = new InMemoryTracer();
        $model = new TelemetryModel(
            new FlakyStreamingModel(2),
            new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()),
        );
        $token = new CancellationToken();
        $token->cancel();

        try {
            iterator_to_array(
                $model->stream([Message::user('hi')], new StreamOptions(cancellationSignal: $token)),
                false,
            );
            self::fail('Expected model failure to propagate.');
        } catch (\RuntimeException) {
            $record = $tracer->spans()[0];
            self::assertSame('CancellationToken', $record->attributes['strands.cancellation.type']);
            self::assertSame([], $record->exceptions);
        }
    }

    public function testHooksCloseAllSpansOnAfterInvocationEvent(): void
    {
        $tracer = new InMemoryTracer();
        $hooks = new TelemetryHooks(new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()));
        $registry = new HookRegistry();
        $registry->addProvider($hooks);

        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));
        $registry->dispatch(new BeforeInvocationEvent($agent));
        self::assertCount(0, $tracer->spans());

        $registry->dispatch(new AfterInvocationEvent($agent, Message::user('hi')));

        $records = $tracer->spans();
        self::assertCount(1, $records);
        self::assertTrue($records[0]->endedAt !== null);
    }

    public function testTypeForNullSignalIsNull(): void
    {
        self::assertNull(SpanCancellation::typeFor(null));
        self::assertSame('CancellationToken', SpanCancellation::typeFor(new CancellationToken()));
    }
}
