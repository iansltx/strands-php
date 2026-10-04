<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\HookRegistry;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryHooks;
use Strands\Tests\Fixtures\ScriptedModel;

/**
 * Parity for upstream cd98383d: execute_tool spans record gen_ai.tool.call.arguments and
 * gen_ai.tool.call.result, with the result attribute scoped to successful executions
 * (error-status spans omit the result attribute) and both attributes treated by the
 * redaction policy under their canonical names.
 *
 * @see https://github.com/strands-agents/harness-sdk/pull/3550 cd98383d
 */
final class UpstreamTelemetryToolResultScopingTest extends TestCase
{
    public function testSuccessfulToolSpanRecordsResultAttribute(): void
    {
        $tracer = new InMemoryTracer();
        [$registry, $agent] = self::wire($tracer);

        $toolUse = new ToolUseBlock('lookup', 'call-1', ['key' => 'secret']);
        $registry->dispatch(new BeforeToolCallEvent($agent, $toolUse));
        $registry->dispatch(new AfterToolCallEvent(
            $agent,
            $toolUse,
            new ToolResultBlock('call-1', 'success', [new TextBlock('42')]),
        ));

        $attributes = $tracer->spans()[0]->attributes;
        self::assertSame(
            '[{"text":"42"}]',
            $attributes['gen_ai.tool.call.result'],
        );
        self::assertSame('success', $attributes['gen_ai.tool.call.status']);
        self::assertSame('{"key":"secret"}', $attributes['gen_ai.tool.call.arguments']);
    }

    public function testErrorStatusToolSpanOmitsResultAttribute(): void
    {
        $tracer = new InMemoryTracer();
        [$registry, $agent] = self::wire($tracer);

        $toolUse = new ToolUseBlock('explode', 'call-1', []);
        $registry->dispatch(new BeforeToolCallEvent($agent, $toolUse));
        $registry->dispatch(new AfterToolCallEvent(
            $agent,
            $toolUse,
            new ToolResultBlock('call-1', 'error', [new TextBlock('tool exploded')]),
        ));

        $attributes = $tracer->spans()[0]->attributes;
        self::assertArrayNotHasKey('gen_ai.tool.call.result', $attributes);
        self::assertSame('error', $attributes['gen_ai.tool.call.status']);
    }

    public function testErrorStatusToolSpanStillRecordsExplicitException(): void
    {
        $tracer = new InMemoryTracer();
        [$registry, $agent] = self::wire($tracer);

        $toolUse = new ToolUseBlock('explode', 'call-1', []);
        $error = new \RuntimeException('handler failed');
        $registry->dispatch(new BeforeToolCallEvent($agent, $toolUse));
        $registry->dispatch(new AfterToolCallEvent(
            $agent,
            $toolUse,
            new ToolResultBlock('call-1', 'error', [new TextBlock('tool exploded')]),
            error: $error,
        ));

        $record = $tracer->spans()[0];
        self::assertArrayNotHasKey('gen_ai.tool.call.result', $record->attributes);
        self::assertCount(1, $record->exceptions);
        self::assertSame('handler failed', $record->exceptions[0]->message);
    }

    public function testToolAttributesFollowCanonicalRedactionPolicyNames(): void
    {
        $previous = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        try {
            putenv('OTEL_SEMCONV_STABILITY_OPT_IN=gen_ai_unredacted_attributes=gen_ai.tool.call.result');
            $tracer = new InMemoryTracer();
            $telemetry = new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter());
            $hooks = new TelemetryHooks($telemetry);
            $registry = new HookRegistry();
            $registry->addProvider($hooks);
            $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: []));

            $toolUse = new ToolUseBlock('lookup', 'call-1', ['key' => 'secret']);
            $registry->dispatch(new BeforeToolCallEvent($agent, $toolUse));
            $registry->dispatch(new AfterToolCallEvent(
                $agent,
                $toolUse,
                new ToolResultBlock('call-1', 'success', [new TextBlock('42')]),
                duration: 0.75,
            ));

            $attributes = $tracer->spans()[0]->attributes;
            self::assertSame('[REDACTED]', $attributes['gen_ai.tool.call.arguments']);
            self::assertSame('success', $attributes['gen_ai.tool.call.status']);
            self::assertSame(0.75, $attributes['gen_ai.tool.call.duration']);
            self::assertSame('[{"text":"42"}]', $attributes['gen_ai.tool.call.result']);
        } finally {
            putenv($previous === false ? 'OTEL_SEMCONV_STABILITY_OPT_IN' : 'OTEL_SEMCONV_STABILITY_OPT_IN=' . $previous);
        }
    }

    public function testErrorStatusToolSpanKeepsRedactedResultSuppressed(): void
    {
        $previous = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        try {
            putenv('OTEL_SEMCONV_STABILITY_OPT_IN=gen_ai_unredacted_attributes=gen_ai.tool.call.result');
            $tracer = new InMemoryTracer();
            [$registry, $agent] = self::wire($tracer);

            $toolUse = new ToolUseBlock('explode', 'call-1', []);
            $registry->dispatch(new BeforeToolCallEvent($agent, $toolUse));
            $registry->dispatch(new AfterToolCallEvent(
                $agent,
                $toolUse,
                new ToolResultBlock('call-1', 'error', [new TextBlock('tool exploded')]),
            ));

            $attributes = $tracer->spans()[0]->attributes;
            self::assertArrayNotHasKey('gen_ai.tool.call.result', $attributes);
        } finally {
            putenv($previous === false ? 'OTEL_SEMCONV_STABILITY_OPT_IN' : 'OTEL_SEMCONV_STABILITY_OPT_IN=' . $previous);
        }
    }

    /** @return array{0: HookRegistry, 1: Agent} */
    private static function wire(InMemoryTracer $tracer): array
    {
        $hooks = new TelemetryHooks(new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()));
        $registry = new HookRegistry();
        $registry->addProvider($hooks);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: []));

        return [$registry, $agent];
    }
}
