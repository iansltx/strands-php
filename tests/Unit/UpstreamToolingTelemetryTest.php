<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\Message;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\Usage;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\FlakyStreamingModel;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

final class UpstreamToolingTelemetryTest extends TestCase
{
    public function testAgentModelAndToolSpansUseSemanticAttributesAndRedaction(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = new Telemetry(
            new TelemetryConfig(unredactedAttributes: ['gen_ai.output.*']),
            $tracer,
            new InMemoryMeter()
        );
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::toolUse('lookup', 'call-1', '{"key":"secret"}'), Events::text('done')]),
            tools: [FunctionTool::fromCallable(static fn(string $key): string => $key, 'lookup')],
            systemPrompt: 'private instruction',
            plugins: [$telemetry->plugin()],
        ));

        $agent->invoke('private input');
        $records = $tracer->spans();
        $toolSpans = array_values(array_filter($records, static fn($span): bool => $span->name === 'execute_tool'));
        $agentSpans = array_values(array_filter($records, static fn($span): bool => $span->name === 'invoke_agent'));
        self::assertCount(1, $toolSpans);
        self::assertCount(1, $agentSpans);
        self::assertSame('[REDACTED]', $toolSpans[0]->attributes['gen_ai.tool.call.arguments']);
        self::assertSame('[REDACTED]', $toolSpans[0]->attributes['gen_ai.tool.call.result']);
        self::assertSame('call-1', $toolSpans[0]->attributes['gen_ai.tool.call.id']);
        self::assertSame('success', $toolSpans[0]->attributes['gen_ai.tool.call.status']);
        self::assertSame('[REDACTED]', $agentSpans[0]->attributes['gen_ai.system_instructions']);
        self::assertStringContainsString('done', (string) $agentSpans[0]->attributes['gen_ai.output.messages']);
    }

    public function testFailedInvocationEndsAgentSpanAndRecordsException(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter());
        $agent = new Agent(new AgentConfig(
            new FlakyStreamingModel(1),
            plugins: [$telemetry->plugin()],
            retryStrategy: null
        ));
        try {
            $agent->invoke('hello');
            self::fail('Expected model failure.');
        } catch (\RuntimeException) {
            $agents = array_values(array_filter($tracer->spans(), static fn($span): bool => $span->name === 'invoke_agent'));
            self::assertCount(1, $agents);
            self::assertCount(1, $agents[0]->exceptions);
        }
    }

    public function testCacheUsageDualEmitsStableAndLegacyNames(): void
    {
        $previous = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        putenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        try {
            $tracer = new InMemoryTracer();
            $model = new TelemetryModel(new ScriptedModel([
                [new ModelMetadataEvent(new Usage(12, 3, 5, 7))],
            ]), new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()));
            iterator_to_array($model->stream([Message::user('hello')]), false);
            $attributes = $tracer->spans()[0]->attributes;
            self::assertSame(12, $attributes['gen_ai.usage.input_tokens']);
            self::assertSame(5, $attributes['gen_ai.usage.cache_read.input_tokens']);
            self::assertSame(7, $attributes['gen_ai.usage.cache_creation.input_tokens']);
            self::assertSame(5, $attributes['gen_ai.usage.cache_read_input_tokens']);
            self::assertSame(7, $attributes['gen_ai.usage.cache_write_input_tokens']);
        } finally {
            putenv($previous === false ? 'OTEL_SEMCONV_STABILITY_OPT_IN' : 'OTEL_SEMCONV_STABILITY_OPT_IN=' . $previous);
        }
    }

    public function testLatestConventionsSuppressDeprecatedCacheAliases(): void
    {
        $previous = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        putenv('OTEL_SEMCONV_STABILITY_OPT_IN=gen_ai_latest_experimental');
        try {
            $tracer = new InMemoryTracer();
            $model = new TelemetryModel(new ScriptedModel([
                [new ModelMetadataEvent(new Usage(12, 3, 5, 7))],
            ]), new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()));
            iterator_to_array($model->stream([Message::user('hello')]), false);
            $attributes = $tracer->spans()[0]->attributes;
            self::assertSame(5, $attributes['gen_ai.usage.cache_read.input_tokens']);
            self::assertArrayNotHasKey('gen_ai.usage.cache_read_input_tokens', $attributes);
            self::assertArrayNotHasKey('gen_ai.usage.cache_write_input_tokens', $attributes);
        } finally {
            putenv($previous === false ? 'OTEL_SEMCONV_STABILITY_OPT_IN' : 'OTEL_SEMCONV_STABILITY_OPT_IN=' . $previous);
        }
    }

    public function testDisabledTelemetryDoesNotRecordRuntimeSpans(): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = new Telemetry(new TelemetryConfig(enabled: false), $tracer, new InMemoryMeter());
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('done')]),
            plugins: [$telemetry->plugin()]
        ));

        $agent->invoke('hello');

        self::assertSame([], $tracer->spans());
    }

    public function testEnvironmentRedactionSupportsTrailingWildcardsAndEmptyAllowlist(): void
    {
        $previous = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        try {
            putenv('OTEL_SEMCONV_STABILITY_OPT_IN=gen_ai_unredacted_attributes=gen_ai.output.*;gen_ai.system_instructions');
            $config = new TelemetryConfig();
            self::assertSame('secret', $config->redact('gen_ai.output.messages', 'secret'));
            self::assertSame('secret', $config->redact('gen_ai.system_instructions', 'secret'));
            self::assertSame('[REDACTED]', $config->redact('gen_ai.input.messages', 'secret'));
            putenv('OTEL_SEMCONV_STABILITY_OPT_IN=gen_ai_unredacted_attributes=');
            self::assertSame('[REDACTED]', (new TelemetryConfig())->redact('gen_ai.output.messages', 'secret'));
        } finally {
            putenv($previous === false ? 'OTEL_SEMCONV_STABILITY_OPT_IN' : 'OTEL_SEMCONV_STABILITY_OPT_IN=' . $previous);
        }
    }
}
