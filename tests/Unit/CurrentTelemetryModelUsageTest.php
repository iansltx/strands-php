<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;
use Strands\Models\ModelContentBlockStopEvent;
use Strands\Models\ModelMessageStartEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\SpanRecord;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

final class CurrentTelemetryModelUsageTest extends TestCase
{
    public function testModelOnlyFlagRecordsOneCopyOfUsageAcrossAgentModelHooksAndDecorator(): void
    {
        self::withFlags('gen_ai_usage_on_model_spans_only, gen_ai_use_latest_invocation_tokens', static function (): void {
            $tracer = new InMemoryTracer();
            $telemetry = Telemetry::create(new TelemetryConfig(), $tracer);
            $model = new ScriptedModel([Events::text('done')]);
            $agent = new Agent(new AgentConfig($model, plugins: [$telemetry->plugin()]));
            self::assertSame('done', $agent->invoke('go')->text());

            $spans = $tracer->spans();
            $usageSpans = array_values(array_filter($spans, static fn (SpanRecord $span): bool => self::usage($span) !== []));
            self::assertSame(['chat'], array_map(static fn (SpanRecord $span): string => $span->name, $usageSpans));
            self::assertSame([
                'gen_ai.usage.input_tokens' => 2,
                'gen_ai.usage.output_tokens' => 3,
                'gen_ai.usage.prompt_tokens' => 2,
                'gen_ai.usage.completion_tokens' => 3,
                'gen_ai.usage.total_tokens' => 5,
            ], self::usage($usageSpans[0]));

            $standalone = $telemetry->plugin()->decorateModel($model);
            iterator_to_array($standalone->stream([Message::user('direct')]));
            $latest = $tracer->spans()[count($spans)];
            self::assertSame('model.stream', $latest->name);
            self::assertSame('chat', $latest->attributes['gen_ai.operation.name']);
            self::assertSame(5, self::usage($latest)['gen_ai.usage.total_tokens']);
        });
    }

    public function testLatestTelemetryFormatsReasoningAndReportsOptInToolDefinitions(): void
    {
        self::withFlags('gen_ai_latest_experimental, gen_ai_tool_definitions', static function (): void {
            $tracer = new InMemoryTracer();
            $telemetry = Telemetry::create(new TelemetryConfig(), $tracer);
            $model = new ScriptedModel([[
                new ModelMessageStartEvent(Role::Assistant),
                new ModelContentBlockStartEvent(),
                new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'text' => 'weighed options', 'signature' => 'opaque-signature']),
                new ModelContentBlockStopEvent(),
                new ModelContentBlockStartEvent(),
                new ModelContentBlockDeltaEvent(['type' => 'reasoningContentDelta', 'redactedContent' => 'hidden-provider-data']),
                new ModelContentBlockStopEvent(),
                new ModelContentBlockStartEvent(),
                new ModelContentBlockDeltaEvent(['type' => 'textDelta', 'text' => 'answer']),
                new ModelContentBlockStopEvent(),
                new ModelMessageStopEvent(StopReason::EndTurn),
            ]]);
            $tool = new FunctionTool('lookup', 'Look something up.', ['type' => 'object'], static fn (): string => 'ok');
            $agent = new Agent(new AgentConfig($model, tools: [$tool], plugins: [$telemetry->plugin()]));
            self::assertSame('answer', $agent->invoke(new InjectedBlock('background context', 'test'))->text());

            $byName = array_column($tracer->spans(), null, 'name');
            $agentSpan = $byName['invoke_agent'];
            self::assertSame(
                [['name' => 'lookup', 'description' => 'Look something up.', 'inputSchema' => ['type' => 'object'], 'outputSchema' => null]],
                json_decode((string) $agentSpan->attributes['gen_ai.tool.definitions'], true, flags: JSON_THROW_ON_ERROR)
            );
            $chat = $byName['chat'];
            self::assertSame(
                [['role' => 'user', 'parts' => [['type' => 'text', 'content' => 'background context']]]],
                json_decode((string) $chat->attributes['gen_ai.input.messages'], true, flags: JSON_THROW_ON_ERROR)
            );
            $output = (string) $chat->attributes['gen_ai.output.messages'];
            self::assertSame([['role' => 'assistant', 'parts' => [
                ['type' => 'reasoning', 'content' => 'weighed options'],
                ['type' => 'reasoningContent'],
                ['type' => 'text', 'content' => 'answer'],
            ], 'finish_reason' => StopReason::EndTurn->value]], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('opaque-signature', $output);
            self::assertStringNotContainsString('hidden-provider-data', $output);
        });
    }

    public function testLatestInvocationUsageDoesNotIncludeEarlierInvocations(): void
    {
        self::withFlags('gen_ai_use_latest_invocation_tokens', static function (): void {
            $tracer = new InMemoryTracer();
            $telemetry = Telemetry::create(new TelemetryConfig(), $tracer);
            $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')]), plugins: [$telemetry->plugin()]));
            $agent->invoke('first');
            $result = $agent->invoke('second');
            self::assertSame(10, $result->metrics->accumulatedUsage->totalTokens());
            $agentSpans = array_values(array_filter($tracer->spans(), static fn (SpanRecord $span): bool => $span->name === 'invoke_agent'));
            self::assertCount(2, $agentSpans);
            self::assertSame(5, self::usage($agentSpans[1])['gen_ai.usage.total_tokens']);
            self::assertArrayNotHasKey('gen_ai.tool.definitions', $agentSpans[1]->attributes);
        });
    }

    /** @return array<string, bool|int|float|string|null> */
    private static function usage(SpanRecord $span): array
    {
        return array_filter($span->attributes, static fn (string $key): bool => str_starts_with($key, 'gen_ai.usage.'), ARRAY_FILTER_USE_KEY);
    }

    /** @param callable(): void $body */
    private static function withFlags(string $flags, callable $body): void
    {
        $previous = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        putenv('OTEL_SEMCONV_STABILITY_OPT_IN=' . $flags);
        try {
            $body();
        } finally {
            putenv($previous === false ? 'OTEL_SEMCONV_STABILITY_OPT_IN' : 'OTEL_SEMCONV_STABILITY_OPT_IN=' . $previous);
        }
    }
}
