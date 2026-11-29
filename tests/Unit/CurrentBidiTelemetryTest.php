<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\DeferredFuture;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Hooks\BidiBargeInHookEvent;
use Strands\Bidi\Hooks\BidiResponseStopHookEvent;
use Strands\Bidi\Models\BidiModel;
use Strands\Bidi\Models\ConnectionConfig;
use Strands\Bidi\Models\ConnectionTimeoutError;
use Strands\Bidi\Models\RestartableBidiModel;
use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiBargeInEvent;
use Strands\Bidi\Types\BidiResponseStartEvent;
use Strands\Bidi\Types\BidiResponseStopEvent;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Bidi\Types\BidiUsageEvent;
use Strands\Bidi\Types\TokenDetails;
use Strands\Messages\ToolUseBlock;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\SpanRecord;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryContext;
use Strands\Tools\FunctionTool;

final class CurrentBidiTelemetryTest extends TestCase
{
    public function testSessionTracesResponsesAudioUsageBargeInAndToolsWithoutLeakingContext(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = Telemetry::create(new TelemetryConfig(unredactedAttributes: []), $tracer);
        $sentTool = new DeferredFuture();
        $model = $this->createMock(BidiModel::class);
        $model->method('modelId')->willReturn('voice-model');
        $model->expects(self::once())->method('send')->willReturnCallback(static function () use ($sentTool): void {
            $sentTool->complete();
        });
        $model->method('receive')->willReturnCallback(static function () use ($sentTool): \Generator {
            yield new BidiResponseStartEvent('answer');
            yield new BidiAudioDeltaEvent('AAE=', 'pcm', 24000, 1, 'audio');
            yield new BidiUsageEvent(3, 4, 11, new TokenDetails(cacheRead: 2));
            yield new BidiBargeInEvent();
            yield new BidiResponseStopEvent('answer');
            yield new BidiToolUseBlocksEvent([new ToolUseBlock('lookup', 'query-id', ['query' => 'private'])]);
            $sentTool->getFuture()->await();
            yield new BidiResponseStartEvent('text-only');
            yield new BidiUsageEvent(5, 1, 6);
            yield new BidiResponseStopEvent('text-only');
        });
        $tool = new FunctionTool('lookup', 'Look up a result.', ['type' => 'object'], static function () use ($telemetry): string {
            $telemetry->startSpan('tool callback')->end();
            return 'private output';
        });
        $agent = new BidiAgent($model, [$tool], 'Private instructions.', name: 'Voice', telemetry: $telemetry);
        $carrier = TelemetryContext::create(traceId: str_repeat('a', 32), spanId: str_repeat('b', 16));
        $hooks = [];
        $agent->addHook(BidiBargeInHookEvent::class, static function (BidiBargeInHookEvent $event) use (&$hooks, $agent): void {
            self::assertSame($agent, $event->agent);
            $hooks[] = 'barge-in';
        });
        $agent->addHook(BidiResponseStopHookEvent::class, static function (BidiResponseStopHookEvent $event) use (&$hooks): void {
            $hooks[] = $event->responseId;
        });

        CurrentContext::run($carrier, $agent->start(...));
        try {
            foreach ($agent->receive() as $event) {
                self::assertNull(CurrentContext::current());
            }
        } finally {
            $agent->stop();
        }

        $session = self::named($tracer, 'bidi_session Voice');
        $sessionContext = $session->context;
        self::assertInstanceOf(TelemetryContext::class, $sessionContext);
        self::assertSame($carrier->traceId, $sessionContext->traceId);
        self::assertSame($carrier->spanId, $sessionContext->parentSpanId);
        self::assertSame('voice-model', $session->attributes['gen_ai.request.model']);
        self::assertSame('["lookup"]', $session->attributes['gen_ai.agent.tools']);
        self::assertSame('[REDACTED]', $session->attributes['gen_ai.system_instructions']);
        self::assertSame(8, $session->attributes['gen_ai.usage.input_tokens']);
        self::assertSame(5, $session->attributes['gen_ai.usage.output_tokens']);
        self::assertSame(17, $session->attributes['gen_ai.usage.total_tokens']);
        self::assertSame(2, $session->attributes['gen_ai.usage.cache_read.input_tokens']);
        self::assertSame('bidi_barge_in', $session->events[0]->name);
        self::assertSame(['barge-in', 'answer', 'text-only'], $hooks);

        $connect = self::named($tracer, 'bidi_connect');
        $toolSpan = self::named($tracer, 'execute_tool lookup');
        foreach ([$connect, $toolSpan] as $child) {
            self::assertSame($sessionContext->spanId, $child->context?->parentSpanId);
        }
        self::assertSame('query-id', $toolSpan->attributes['gen_ai.tool.call.id']);
        self::assertSame('success', $toolSpan->attributes['gen_ai.tool.call.status']);
        self::assertSame('[REDACTED]', $toolSpan->attributes['gen_ai.tool.call.arguments']);
        self::assertSame('[REDACTED]', $toolSpan->attributes['gen_ai.tool.call.result']);
        self::assertSame($toolSpan->context?->spanId, self::named($tracer, 'tool callback')->context?->parentSpanId);

        $responses = array_values(array_filter($tracer->spans(), static fn (SpanRecord $span): bool => $span->name === 'bidi_response'));
        self::assertCount(2, $responses);
        self::assertSame($sessionContext->spanId, $responses[0]->context?->parentSpanId);
        self::assertSame('answer', $responses[0]->attributes['gen_ai.response.id']);
        self::assertIsInt($responses[0]->attributes['gen_ai.server.time_to_first_audio']);
        self::assertGreaterThanOrEqual(0, $responses[0]->attributes['gen_ai.server.time_to_first_audio']);
        self::assertSame('text-only', $responses[1]->attributes['gen_ai.response.id']);
        self::assertArrayNotHasKey('gen_ai.server.time_to_first_audio', $responses[1]->attributes);
        self::assertNull(CurrentContext::current());
    }

    public function testFailedStartClosesBothConnectionAndSessionSpans(): void
    {
        $tracer = new InMemoryTracer();
        $error = new \RuntimeException('connection failed');
        $model = $this->createMock(BidiModel::class);
        $model->expects(self::once())->method('start')->willThrowException($error);
        $model->expects(self::once())->method('stop');
        $agent = new BidiAgent($model, name: 'Voice', telemetry: Telemetry::create(tracer: $tracer));
        try {
            $agent->start();
            self::fail('Expected a connection failure.');
        } catch (\RuntimeException $failure) {
            self::assertSame($error, $failure);
        }

        self::assertCount(2, $tracer->spans());
        $closed = self::named($tracer, 'bidi_connect');
        $session = self::named($tracer, 'bidi_session Voice');
        self::assertSame($session->context?->spanId, $closed->context?->parentSpanId);
        self::assertSame('connection failed', $closed->exceptions[0]->message);
        self::assertSame('connection failed', $session->exceptions[0]->message);
    }

    public function testRecoveredTimeoutClosesTheOldResponseAndRecordsASuccessfulRestart(): void
    {
        $tracer = new InMemoryTracer();
        $started = false;
        $model = $this->createMock(RestartableBidiModel::class);
        $model->method('connectionConfig')->willReturn(new ConnectionConfig());
        $model->expects(self::once())->method('restart');
        $model->expects(self::exactly(2))->method('receive')->willReturnCallback(static function () use (&$started): \Generator {
            if (!$started) {
                $started = true;
                yield new BidiResponseStartEvent('old');
                yield new BidiUsageEvent(2, 2, 4);
                throw new ConnectionTimeoutError('provider connection expired');
            }
            yield new BidiResponseStartEvent('new');
            yield new BidiUsageEvent(3, 2, 5);
            yield new BidiResponseStopEvent('new');
        });
        $agent = new BidiAgent($model, name: 'Voice', telemetry: Telemetry::create(tracer: $tracer));
        $agent->start();
        try {
            iterator_to_array($agent->receive());
        } finally {
            $agent->stop();
        }

        $restart = self::named($tracer, 'bidi_connection_restart');
        self::assertSame('timeout', $restart->attributes['gen_ai.bidi.restart_reason']);
        self::assertSame('provider connection expired', $restart->attributes['gen_ai.bidi.restart_error_message']);
        self::assertSame([], $restart->exceptions);
        $session = self::named($tracer, 'bidi_session Voice');
        self::assertSame($session->context?->spanId, $restart->context?->parentSpanId);
        self::assertSame([], $session->exceptions);
        self::assertSame(9, $session->attributes['gen_ai.usage.total_tokens']);
        $old = self::named($tracer, 'bidi_response');
        self::assertSame('old', $old->attributes['gen_ai.response.id']);
        self::assertSame('provider connection expired', $old->exceptions[0]->message);
    }

    private static function named(InMemoryTracer $tracer, string $name): SpanRecord
    {
        $span = array_find($tracer->spans(), static fn (SpanRecord $span): bool => $span->name === $name);
        self::assertInstanceOf(SpanRecord::class, $span);
        return $span;
    }

    public function testDisabledTelemetryDoesNotRecordSpans(): void
    {
        $tracer = new InMemoryTracer();
        $agent = new BidiAgent($this->createStub(BidiModel::class), telemetry: Telemetry::disabled(tracer: $tracer));
        $agent->start();
        $agent->stop();

        self::assertSame([], $tracer->spans());
    }
}
