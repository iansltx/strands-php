<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Harness\Config;
use Strands\Harness\Harness;
use Strands\Plugins\Plugin;
use Strands\Telemetry\ExportingTracer;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\StrandsTelemetry;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryPlugin;
use Strands\Telemetry\TraceContextPropagator;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CurrentHarnessTelemetryTest extends TestCase
{
    public function testUnsetOrNoneExporterDoesNotInstallGlobalTelemetry(): void
    {
        putenv('OTEL_TRACES_EXPORTER');
        $baseline = Telemetry::current();
        self::assertFalse(self::agent()->pluginRegistry()->has('telemetry'));

        putenv('OTEL_TRACES_EXPORTER=console, none, otlp');
        self::assertFalse(self::agent()->pluginRegistry()->has('telemetry'));
        self::assertSame($baseline, Telemetry::current());
        self::assertNull(StrandsTelemetry::explicitlyConfiguredTelemetry());
    }

    public function testExistingTelemetryAndPropagatorAreUsedWithoutAddingExporters(): void
    {
        putenv('OTEL_TRACES_EXPORTER=otlp,console');
        $tracer = new InMemoryTracer();
        $telemetry = Telemetry::create(tracer: $tracer);
        $propagator = new TraceContextPropagator();
        $facade = (new StrandsTelemetry($telemetry))->setupPropagator($propagator);
        $agent = self::agent();

        self::assertSame('done', $agent->invoke('hello')->text());
        self::assertSame($telemetry, Telemetry::current());
        self::assertSame($propagator, StrandsTelemetry::getPropagator());
        self::assertSame([], $facade->exporters());
        self::assertContains('invoke_agent', array_column($tracer->spans(), 'name'));
        self::assertContains('chat', array_column($tracer->spans(), 'name'));
    }

    public function testOptInConfiguresTraceExporterOnceWithTheRequestedResource(): void
    {
        putenv('OTEL_TRACES_EXPORTER=Console, console');
        putenv('OTEL_SERVICE_NAME=test-service');
        putenv('OTEL_RESOURCE_ATTRIBUTES=service.name=attribute-name,deployment.environment=test');
        $first = self::agent()->pluginRegistry()->get('telemetry');
        $second = self::agent()->pluginRegistry()->get('telemetry');

        self::assertInstanceOf(TelemetryPlugin::class, $first);
        self::assertInstanceOf(TelemetryPlugin::class, $second);
        self::assertSame($first->telemetry(), $second->telemetry());
        self::assertSame(Telemetry::current(), $first->telemetry());
        self::assertInstanceOf(ExportingTracer::class, $first->telemetry()->tracer);
        self::assertSame('test-service', $first->telemetry()->resource()->serviceName);
        self::assertSame('test', $first->telemetry()->resource()->attributes['deployment.environment']);
    }

    public function testAnAgentSpecificTelemetryPluginRemainsInControl(): void
    {
        putenv('OTEL_TRACES_EXPORTER=console');
        $custom = TelemetryPlugin::disabled(pluginName: 'application-tracing');
        $registry = self::agent([$custom])->pluginRegistry();

        self::assertSame($custom, $registry->get('application-tracing'));
        self::assertFalse($registry->has('telemetry'));
        self::assertNull(StrandsTelemetry::explicitlyConfiguredTelemetry());
    }

    /** @param list<Plugin> $plugins */
    private static function agent(array $plugins = []): Agent
    {
        return Harness::create(Config::define([
            'builtinTools' => [], 'builtinPlugins' => [], 'session' => false,
            'memory' => false, 'skills' => false, 'contextManager' => false,
        ]), new ScriptedModel([Events::text('done')]), plugins: $plugins);
    }
}
