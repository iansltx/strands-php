<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AfterEventLoopCycleEvent;
use Strands\Hooks\BeforeEventLoopCycleEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\SpanRecord;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryContext;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;

final class CurrentTelemetryStreamTest extends TestCase
{
    public function testInterleavedStreamsRestoreTheSameFiberCallersContext(): void
    {
        $parent = TelemetryContext::create();
        $caller = CurrentContext::activate($parent);
        $modelContexts = [];
        $left = $this->agent('left');
        $right = $this->agent('right');
        foreach ([$left, $right] as $agent) {
            $agent->addHook(BeforeModelCallEvent::class, static function (object $event) use (&$modelContexts): void {
                if ($event instanceof BeforeModelCallEvent) {
                    $modelContexts[] = CurrentContext::current();
                }
            });
        }
        try {
            $first = $left->stream('one');
            $second = $right->stream('two');
            self::assertTrue($first->valid());
            self::assertSame($parent, CurrentContext::current());
            self::assertTrue($second->valid());
            self::assertSame($parent, CurrentContext::current());

            $between = TelemetryContext::create();
            $scope = CurrentContext::activate($between);
            try {
                while ($first->valid() || $second->valid()) {
                    $first->next();
                    self::assertSame($between, CurrentContext::current());
                    $second->next();
                    self::assertSame($between, CurrentContext::current());
                }
            } finally {
                $scope->detach();
            }
            self::assertSame('left', $first->getReturn()->text());
            self::assertSame('right', $second->getReturn()->text());
            self::assertSame($parent, CurrentContext::current());
            self::assertCount(2, $modelContexts);
            self::assertInstanceOf(TelemetryContext::class, $modelContexts[0]);
            self::assertInstanceOf(TelemetryContext::class, $modelContexts[1]);
            self::assertSame($parent->traceId, $modelContexts[0]->traceId);
            self::assertSame($parent->traceId, $modelContexts[1]->traceId);
            self::assertNotSame($modelContexts[0]->spanId, $modelContexts[1]->spanId);
        } finally {
            $caller->detach();
        }
        self::assertNull(CurrentContext::current());
    }

    public function testClosingASuspendedStreamRunsCleanupWithTheInvocationContext(): void
    {
        $agent = $this->agent('done');
        $contexts = [];
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$contexts): void {
            if ($event instanceof AfterInvocationEvent) {
                $contexts[] = $event->telemetryContext;
            }
        });
        $stream = $agent->stream('abandon partway');
        self::assertTrue($stream->valid());
        self::assertNull(CurrentContext::current());
        unset($stream);

        self::assertCount(1, $contexts);
        self::assertInstanceOf(TelemetryContext::class, $contexts[0]);
        self::assertNull(CurrentContext::current());
        self::assertSame('done', $agent->invoke('resume ordinary work')->text());
    }

    public function testBoundaryForwardsValuesAndExceptionsSentToAGenerator(): void
    {
        $context = TelemetryContext::create();
        $stream = CurrentContext::isolateStream((static function () use ($context): \Generator {
            $scope = CurrentContext::activate($context);
            try {
                $sent = yield 'first' => 'ready';
                try {
                    yield from self::yieldSecond($sent);
                } catch (\DomainException $error) {
                    self::assertSame($context, CurrentContext::current());
                    return $error->getMessage();
                }
            } finally {
                $scope->detach();
            }
            return '';
        })());

        self::assertSame('first', $stream->key());
        self::assertSame('ready', $stream->current());
        self::assertNull(CurrentContext::current());
        self::assertSame('payload', $stream->send('payload'));
        self::assertSame('second', $stream->key());
        $stream->throw(new \DomainException('forwarded'));
        self::assertSame('forwarded', $stream->getReturn());
        self::assertNull(CurrentContext::current());
    }

    public function testCycleSpansWrapModelAndToolCallsAndRedactToolResultsAsInput(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = Telemetry::create(new TelemetryConfig(unredactedAttributes: ['gen_ai.output.messages']), $tracer);
        $model = new AgenticScriptedModel([Events::toolUse('lookup', 't1', '{}'), Events::text('Summary')]);
        $tool = new FunctionTool('lookup', 'Find an entry.', ['type' => 'object'], static fn (): string => 'private result');
        $agent = new Agent(new AgentConfig($model, tools: [$tool], plugins: [$telemetry->plugin()]));
        $starts = $ends = [];
        $agent->addHook(BeforeEventLoopCycleEvent::class, static function (object $event) use (&$starts): void {
            if ($event instanceof BeforeEventLoopCycleEvent) {
                $starts[] = [$event->cycleId, CurrentContext::current()];
            }
        });
        $agent->addHook(AfterEventLoopCycleEvent::class, static function (object $event) use (&$ends): void {
            if ($event instanceof AfterEventLoopCycleEvent) {
                $ends[] = [$event->cycleId, CurrentContext::current()];
            }
        });

        self::assertSame('Summary', $agent->invoke('Give a summary.')->text());
        $spans = array_values(array_filter($tracer->spans(), static fn (SpanRecord $span): bool => $span->name === 'execute_event_loop_cycle'));
        self::assertSame(['cycle-1', 'cycle-2'], array_column($starts, 0));
        self::assertSame($starts, $ends);
        self::assertSame('cycle-1', $spans[0]->attributes['event_loop.cycle_id']);
        self::assertSame('[REDACTED]', $spans[0]->attributes['tool.result']);
        self::assertSame('[REDACTED]', $spans[1]->attributes['gen_ai.input.messages']);
        $output = $spans[1]->attributes['gen_ai.output.messages'];
        self::assertIsString($output);
        self::assertStringContainsString('Summary', $output);
    }

    /**
     * @return \Generator<string, mixed, mixed, void>
     * @throws \DomainException An exception injected by the consumer.
     * @phpstan-ignore throws.unusedType (The test invokes Generator::throw while suspended here.)
     */
    private static function yieldSecond(mixed $value): \Generator
    {
        yield 'second' => $value;
    }

    private function agent(string $reply): Agent
    {
        return new Agent(new AgentConfig(new AgenticScriptedModel([Events::text($reply)]), plugins: [Telemetry::inMemory()->plugin()]));
    }
}
