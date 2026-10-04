<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\HookRegistry;
use Strands\Messages\CachePointBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\StreamOptions;
use Strands\Telemetry\ContentParts;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryHooks;
use Strands\Telemetry\TelemetryModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

/**
 * Parity for upstream e5ebbd67 (semantic system instructions for agent/model spans) and
 * the 2d6e6502 redaction-policy detail that allowlist entries are whitespace-trimmed.
 *
 * @see https://github.com/strands-agents/harness-sdk/pull/4222 e5ebbd67
 * @see https://github.com/strands-agents/harness-sdk/pull/3111 2d6e6502
 */
final class UpstreamTelemetrySpanSemanticsTest extends TestCase
{
    public function testAgentSpanRecordsSemanticSystemInstructions(): void
    {
        [$tracer, $hooks, $registry] = self::hooks();
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([]),
            systemPrompt: 'You are a helpful assistant',
        ));

        $registry->dispatch(new BeforeInvocationEvent($agent));
        $registry->dispatch(new AfterInvocationEvent($agent, Message::user('hi')));

        $attributes = $tracer->spans()[0]->attributes;
        self::assertSame(
            '[{"type":"text","content":"You are a helpful assistant"}]',
            $attributes['gen_ai.system_instructions'],
        );
    }

    public function testAgentSpanMapsStructuredSystemPromptToSemanticParts(): void
    {
        [$tracer, , $registry] = self::hooks();
        $agent = new Agent(new AgentConfig(new ScriptedModel([])));
        $agent->setSystemPrompt([new TextBlock('Be helpful'), new CachePointBlock()]);

        $registry->dispatch(new BeforeInvocationEvent($agent));
        $registry->dispatch(new AfterInvocationEvent($agent, Message::user('hi')));

        $attributes = $tracer->spans()[0]->attributes;
        self::assertSame(
            '[{"type":"text","content":"Be helpful"},{"type":"cachePoint","content":{"type":"default"}}]',
            $attributes['gen_ai.system_instructions'],
        );
    }

    public function testAgentSpanWithoutSystemPromptOmitsSystemInstructions(): void
    {
        [, , $registry] = self::hooks();
        $tracer = new InMemoryTracer();
        $registry->addProvider(new TelemetryHooks(new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter())));
        $agent = new Agent(new AgentConfig(new ScriptedModel([])));

        $registry->dispatch(new BeforeInvocationEvent($agent));
        $registry->dispatch(new AfterInvocationEvent($agent, Message::user('hi')));

        self::assertArrayNotHasKey('gen_ai.system_instructions', $tracer->spans()[0]->attributes);
    }

    public function testModelSpanRecordsSemanticSystemInstructions(): void
    {
        $tracer = new InMemoryTracer();
        $model = new TelemetryModel(
            new ScriptedModel([Events::text('done')]),
            new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()),
        );

        iterator_to_array($model->stream([], new StreamOptions(systemPrompt: 'You are helpful')), false);

        $attributes = $tracer->spans()[0]->attributes;
        self::assertSame(
            '[{"type":"text","content":"You are helpful"}]',
            $attributes['gen_ai.system_instructions'],
        );
    }

    public function testRedactionAllowlistEntriesAreTrimmedBeforeMatching(): void
    {
        $previous = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        try {
            putenv('OTEL_SEMCONV_STABILITY_OPT_IN=gen_ai_unredacted_attributes= gen_ai.system_instructions ; gen_ai.output.*');
            $config = new TelemetryConfig();

            self::assertSame('secret', $config->redact('gen_ai.system_instructions', 'secret'));
            self::assertSame('secret', $config->redact('gen_ai.output.messages', 'secret'));
            self::assertSame('[REDACTED]', $config->redact('gen_ai.input.messages', 'secret'));
        } finally {
            putenv($previous === false ? 'OTEL_SEMCONV_STABILITY_OPT_IN' : 'OTEL_SEMCONV_STABILITY_OPT_IN=' . $previous);
        }
    }

    public function testContentPartsMapBlocksToSemanticParts(): void
    {
        self::assertSame(
            [
                ['type' => 'text', 'content' => 'hello'],
                ['type' => 'tool_call', 'name' => 'lookup', 'id' => 'call-1', 'arguments' => ['q' => 'x']],
                ['type' => 'tool_call_response', 'id' => 'call-1', 'response' => [['text' => 'ok']]],
                ['type' => 'cachePoint', 'content' => ['type' => 'default']],
            ],
            ContentParts::mapBlocks([
                ['text' => 'hello'],
                ['toolUse' => ['name' => 'lookup', 'toolUseId' => 'call-1', 'input' => ['q' => 'x']]],
                ['toolResult' => ['toolUseId' => 'call-1', 'status' => 'success', 'content' => [['text' => 'ok']]]],
                ['cachePoint' => ['type' => 'default']],
            ]),
        );
    }

    public function testModelMetadataStreamRecordsTokenUsage(): void
    {
        $tracer = new InMemoryTracer();
        $model = new TelemetryModel(
            new ScriptedModel([[new ModelMetadataEvent(\Strands\Models\Usage::fromArray([
                'inputTokens' => 12,
                'outputTokens' => 3,
                'cacheReadInputTokens' => 5,
            ]))]]),
            new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()),
        );

        iterator_to_array($model->stream([]), false);

        $attributes = $tracer->spans()[0]->attributes;
        self::assertSame(12, $attributes['gen_ai.usage.input_tokens']);
        self::assertSame(5, $attributes['gen_ai.usage.cache_read.input_tokens']);
    }

    /** @return array{0: InMemoryTracer, 1: TelemetryHooks, 2: HookRegistry} */
    private static function hooks(): array
    {
        $tracer = new InMemoryTracer();
        $hooks = new TelemetryHooks(new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter()));
        $registry = new HookRegistry();
        $registry->addProvider($hooks);

        return [$tracer, $hooks, $registry];
    }
}
