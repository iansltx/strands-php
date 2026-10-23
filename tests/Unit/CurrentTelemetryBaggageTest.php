<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\HookRegistry;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\ExportingTracer;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\MemorySpans;
use Strands\Telemetry\SpanRecord;
use Strands\Telemetry\MetricRecord;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryContext;
use Strands\Telemetry\TelemetryExporter;
use Strands\Telemetry\TelemetryHooks;
use Strands\Telemetry\TelemetryResource;
use Strands\Telemetry\TraceContextPropagator;
use Strands\Tests\Fixtures\ScriptedModel;

final class CurrentTelemetryBaggageTest extends TestCase
{
    public function testW3cBaggageEncodingMetadataEmptyValuesAndCarrierReplacement(): void
    {
        $propagator = new TraceContextPropagator();
        $context = $propagator->extract([
            'TraceParent' => self::context()->traceParent(),
            'Baggage' => 'tenant=a%2Cb%3Bc%3Dd%20e%25%2B;flag=ok,empty=,plus=a+b,bad=%zz,tenant=ignored',
        ]);
        self::assertNotNull($context);
        self::assertSame(['tenant' => 'a,b;c=d e%+', 'empty' => '', 'plus' => 'a+b'], $context->baggage);
        $carrier = $propagator->inject($context, ['Baggage' => 'stale=value', 'TraceParent' => 'stale']);
        self::assertSame('tenant=a%2Cb%3Bc%3Dd%20e%25%2B,empty=,plus=a%2Bb', $carrier['baggage']);
        self::assertEquals($context, $propagator->extract($carrier));
        self::assertArrayNotHasKey('Baggage', $carrier);
        self::assertArrayNotHasKey('baggage', $propagator->inject(self::context(), $carrier));
    }

    public function testBaggagePropagatesWithoutAValidTraceParent(): void
    {
        $propagator = new TraceContextPropagator();
        foreach ([['baggage' => 'tenant=acme'], ['traceparent' => 'invalid', 'baggage' => 'tenant=acme']] as $carrier) {
            $context = $propagator->extract($carrier);
            self::assertNotNull($context);
            self::assertSame(['tenant' => 'acme'], $context->baggage);
            self::assertSame('tenant=acme', $propagator->inject($context)['baggage']);
        }
        self::assertNull($propagator->extract(['baggage' => 'invalid']));
        self::assertNull($propagator->extract(['traceparent' => '00-' . str_repeat('0', 32) . '-' . str_repeat('b', 16) . '-01']));
        self::assertNull($propagator->extract(['traceparent' => strtoupper(self::context()->traceParent())]));
    }

    public function testOptionalStampingAndPredicateUnionReachesExporter(): void
    {
        $exporter = new class implements TelemetryExporter {
            /** @var list<SpanRecord> */
            public array $records = [];
            public function exportSpan(SpanRecord $span, TelemetryResource $resource): void
            {
                $this->records[] = $span;
            }
            public function exportMetric(MetricRecord $metric, TelemetryResource $resource): void
            {
            }
        };
        $context = self::context(['tenant.id' => 't', 'session.id' => 's', 'private' => 'secret']);
        foreach (
            [false, true, static fn(string $key): bool => $key === 'tenant.id', [
            static fn(string $key): bool => $key === 'tenant.id',
            static fn(string $key): bool => $key === 'session.id',
            ], []] as $policy
        ) {
            $config = new TelemetryConfig(baggageProcessor: $policy);
            $tracer = new InMemoryTracer(static fn(): int => 100);
            $telemetry = new Telemetry($config, new ExportingTracer($tracer, $exporter, $config->resource()), new InMemoryMeter());
            CurrentContext::run($context, function () use ($telemetry, $context): void {
                $span = $telemetry->startSpan('probe');
                self::assertSame($context, $span->parent);
                self::assertSame($context->traceId, $span->context->traceId);
                self::assertNotSame($context->spanId, $span->context->spanId);
                self::assertSame($context->baggage, $span->context->baggage);
                $span->end();
            });
            self::assertNotEmpty($exporter->records);
            self::assertSame($tracer->spans()[0]->attributes, $exporter->records[array_key_last($exporter->records) ?? throw new \LogicException('Expected an exported span.')]->attributes);
        }
        self::assertArrayNotHasKey('tenant.id', $exporter->records[0]->attributes);
        self::assertSame('secret', $exporter->records[1]->attributes['private']);
        self::assertSame('t', $exporter->records[2]->attributes['tenant.id']);
        self::assertArrayNotHasKey('session.id', $exporter->records[2]->attributes);
        self::assertSame('s', $exporter->records[3]->attributes['session.id']);
        self::assertArrayNotHasKey('private', $exporter->records[3]->attributes);
        self::assertArrayNotHasKey('tenant.id', $exporter->records[4]->attributes);
        self::assertNull(CurrentContext::current());
    }

    public function testScopesRestoreAfterExceptionsOutOfOrderDetachAndFiberInterleaving(): void
    {
        $outer = self::context(['request' => 'outer']);
        $inner = self::context(['request' => 'inner']);
        $scope = CurrentContext::activate($outer);
        try {
            $fiber = new \Fiber(function () use ($inner): void {
                self::assertNull(CurrentContext::current());
                CurrentContext::run($inner, function () use ($inner): void {
                    \Fiber::suspend(CurrentContext::current());
                    self::assertSame($inner, CurrentContext::current());
                });
                self::assertNull(CurrentContext::current());
            });
            self::assertSame($inner, $fiber->start());
            self::assertSame($outer, CurrentContext::current());
            $fiber->resume();
            try {
                CurrentContext::run($inner, static function (): never {
                    throw new \RuntimeException('probe');
                });
            } catch (\RuntimeException) {
                self::assertSame($outer, CurrentContext::current());
            }
            $child = CurrentContext::activate($inner);
            $scope->detach();
            self::assertSame($inner, CurrentContext::current());
            $child->detach();
            $child->detach();
            self::assertNull(CurrentContext::current());
        } finally {
            $scope->detach();
        }
    }

    public function testHooksExposeToolContextRestoreNestedAgentsAndCleanUpOrphans(): void
    {
        $telemetry = Telemetry::create();
        $registry = new HookRegistry();
        $registry->addProvider(new TelemetryHooks($telemetry));
        $agent = new Agent(new AgentConfig(new ScriptedModel([])));
        $nested = new Agent(new AgentConfig(new ScriptedModel([])));
        $tool = new ToolUseBlock('call', 'probe', []);
        CurrentContext::run(self::context(['tenant.id' => 't']), function () use ($registry, $agent, $nested, $tool): void {
            $incoming = CurrentContext::current();
            $registry->dispatch(new BeforeInvocationEvent($agent));
            $invocation = CurrentContext::current();
            self::assertNotSame($incoming, $invocation);
            $registry->dispatch(new BeforeToolCallEvent($agent, $tool));
            $toolContext = CurrentContext::current();
            self::assertNotSame($invocation, $toolContext);
            self::assertSame(['tenant.id' => 't'], $toolContext?->baggage);
            $registry->dispatch(new BeforeInvocationEvent($nested));
            $registry->dispatch(new AfterInvocationEvent($nested, Message::assistant('done')));
            self::assertSame($toolContext, CurrentContext::current());
            $registry->dispatch(new AfterToolCallEvent($agent, $tool, new ToolResultBlock('call', 'success', [])));
            self::assertSame($invocation, CurrentContext::current());
            $registry->dispatch(new BeforeToolCallEvent($agent, $tool));
            $registry->dispatch(new AfterInvocationEvent($agent, Message::assistant('done')));
            self::assertSame($incoming, CurrentContext::current());
        });
        self::assertNull(CurrentContext::current());
    }

    public function testRealToolInvocationsPropagateIsolatedBaggageAcrossInterleavedFibers(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = Telemetry::create(new TelemetryConfig(baggageProcessor: true), $tracer);
        $carriers = [];
        $makeFiber = function (string $tenant) use ($telemetry, &$carriers): \Fiber {
            return new \Fiber(function () use ($tenant, $telemetry, &$carriers): void {
                CurrentContext::run(self::context(['tenant.id' => $tenant]), function () use ($tenant, $telemetry, &$carriers): void {
                    $tool = \Strands\Tools\FunctionTool::fromCallable(function () use ($tenant, &$carriers): string {
                        $context = CurrentContext::current();
                        self::assertNotNull($context);
                        $carriers[$tenant] = (new TraceContextPropagator())->inject($context);
                        \Fiber::suspend($context);
                        self::assertSame($context, CurrentContext::current());
                        return 'ok';
                    }, 'probe');
                    $agent = new Agent(new AgentConfig(new ScriptedModel([
                        \Strands\Tests\Fixtures\Events::toolUse('probe', 'same-id', '{}'),
                        \Strands\Tests\Fixtures\Events::text('done'),
                    ]), tools: [$tool], plugins: [$telemetry->plugin()]));
                    $agent->invoke('run');
                    self::assertSame(['tenant.id' => $tenant], CurrentContext::current()?->baggage);
                });
                self::assertNull(CurrentContext::current());
            });
        };
        $first = $makeFiber('first');
        $second = $makeFiber('second');
        $firstContext = $first->start();
        $secondContext = $second->start();
        self::assertNull(CurrentContext::current());
        self::assertNotSame($firstContext, $secondContext);
        self::assertSame('tenant.id=first', $carriers['first']['baggage']);
        self::assertSame('tenant.id=second', $carriers['second']['baggage']);
        $first->resume();
        $second->resume();
        $toolSpans = array_values(array_filter($tracer->spans(), static fn(SpanRecord $span): bool => $span->name === 'execute_tool'));
        self::assertCount(2, $toolSpans);
        self::assertSame('first', $toolSpans[0]->attributes['tenant.id']);
        self::assertSame('second', $toolSpans[1]->attributes['tenant.id']);
        self::assertStringContainsString('ok', (string) $toolSpans[0]->attributes['gen_ai.tool.call.result']);
        self::assertNull(CurrentContext::current());
    }

    public function testConstructorAttributesWinAndDetachedExtractionDoesNotInheritBaggage(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = Telemetry::create(new TelemetryConfig(attributes: [
            'service.name' => 'custom', 'gen_ai.operation.name' => 'override', 'memory.store.count' => 99,
        ], baggageProcessor: true), $tracer);
        CurrentContext::run(self::context(['tenant' => 't']), function () use ($telemetry): void {
            $spans = new MemorySpans($telemetry);
            $span = $spans->startMemoryAddSpan('q', ['s']);
            $spans->endMemoryAddSpan($span);
            $extract = $spans->startMemoryExtractSpan('s', 1);
            $spans->endMemoryExtractSpan($extract);
        });
        self::assertSame('override', $tracer->spans()[0]->attributes['gen_ai.operation.name']);
        self::assertSame('custom', $tracer->spans()[0]->attributes['service.name']);
        self::assertSame(99, $tracer->spans()[0]->attributes['memory.store.count']);
        self::assertArrayNotHasKey('tenant', $tracer->spans()[1]->attributes);
        self::assertTrue($telemetry->withServiceName('other')->config->baggageProcessor);
        self::assertTrue($telemetry->withAttributes([])->config->baggageProcessor);
    }

    /** @param array<string, string> $baggage */
    private static function context(array $baggage = []): TelemetryContext
    {
        return new TelemetryContext(str_repeat('a', 32), str_repeat('b', 16), baggage: $baggage);
    }
}
