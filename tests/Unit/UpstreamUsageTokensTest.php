<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\GeminiModel;
use Strands\Models\Metrics;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\OpenAIModel;
use Strands\Models\Usage;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Telemetry\EventLoopMetrics;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\MetricsClient;
use Strands\Telemetry\TelemetryUsage;

/**
 * Parity for the upstream contract that `Usage.totalTokens` is a provider-reported
 * counter rather than a derived one.
 *
 * Upstream `event_loop.Usage` requires `totalTokens`, and each provider fills it from
 * its own payload: Anthropic sums all four counters because its `input_tokens` excludes
 * the cache, OpenAI copies `total_tokens` (whose `prompt_tokens` already contains the
 * cached prefix), Bedrock passes `usage` through untouched, and Gemini copies
 * `totalTokenCount`. `telemetry/metrics.py::_total_prompt_tokens` then infers the cache
 * convention from that total: `input + output == total` means the cache is a subset of
 * `inputTokens`, otherwise the cache counters are disjoint and must be added.
 *
 * @see https://github.com/strands-agents/harness-sdk/issues/3546
 */
final class UpstreamUsageTokensTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Usage value object
    // ---------------------------------------------------------------------

    public function testProviderTotalIsReturnedWhenPresent(): void
    {
        $usage = new Usage(10, 5, 80, 20, 115);

        self::assertSame(115, $usage->totalTokens());
        self::assertSame(115, $usage->providerTotalTokens);
    }

    public function testTotalFallsBackToTheDerivedSumWithoutAProviderTotal(): void
    {
        $usage = new Usage(10, 5, 80, 20);

        self::assertNull($usage->providerTotalTokens);
        self::assertSame(15, $usage->totalTokens());
    }

    public function testZeroProviderTotalIsHonouredRatherThanTreatedAsAbsent(): void
    {
        self::assertSame(0, (new Usage(0, 0, null, null, 0))->totalTokens());
    }

    public function testRoundTripThroughTheOwnSerializerDoesNotFabricateAProviderTotal(): void
    {
        // A usage that never saw a provider total must come back without one, otherwise
        // `input + output == total` would hold for every provider and the subset branch
        // would silently drop cached tokens from context sizing.
        $original = new Usage(10, 5, 80, 20);
        $restored = Usage::fromArray($original->toArray());

        self::assertNull($restored->providerTotalTokens);
        self::assertSame(15, $restored->totalTokens());
        self::assertSame(
            10,
            TelemetryUsage::totalPromptTokens($restored, $restored->providerTotalTokens),
            'a fabricated total would have hidden the disjoint cache counters',
        );
        self::assertSame(
            $original->toArray(),
            $restored->toArray(),
            'toArray/fromArray must be a fixed point',
        );
    }

    public function testSerializedShapeIsUnchangedSoPersistedStateStaysCompatible(): void
    {
        $usage = new Usage(10, 5, 80, 20, 115);

        self::assertSame(
            [
                'inputTokens' => 10,
                'outputTokens' => 5,
                'totalTokens' => 115,
                'cacheReadInputTokens' => 80,
                'cacheWriteInputTokens' => 20,
            ],
            $usage->toArray(),
        );
        self::assertArrayNotHasKey('providerTotalTokens', $usage->toArray());
    }

    public function testFromArrayIgnoresEveryProviderTotalSpelling(): void
    {
        foreach (['totalTokens', 'total_tokens', 'totalTokenCount'] as $key) {
            $usage = Usage::fromArray([
                'inputTokens' => 10,
                'outputTokens' => 5,
                'cacheReadInputTokens' => 80,
                $key => 9999,
            ]);

            self::assertNull($usage->providerTotalTokens, $key);
            self::assertSame(15, $usage->totalTokens(), $key);
        }
    }

    public function testJsonRoundTripAlsoAvoidsFabricatingAProviderTotal(): void
    {
        /** @var array<string, mixed> $decoded */
        $decoded = Json::decodeObject(Json::encode(new Usage(10, 5, 80, 20)));

        self::assertNull(Usage::fromArray($decoded)->providerTotalTokens);
    }

    public function testProviderPayloadParsesEachProviderTotalSpelling(): void
    {
        // Bedrock Converse, camelCase exactly like our own persisted shape.
        $bedrock = Usage::fromProviderPayload([
            'inputTokens' => 10,
            'outputTokens' => 5,
            'totalTokens' => 115,
        ]);
        self::assertSame(115, $bedrock->providerTotalTokens);
        self::assertSame(115, $bedrock->totalTokens());
        self::assertSame(10, $bedrock->inputTokens);
        self::assertSame(5, $bedrock->outputTokens);

        // OpenAI chat completions, the Responses API and every OpenAI-compatible server.
        $openai = Usage::fromProviderPayload([
            'prompt_tokens' => 12936,
            'completion_tokens' => 10,
            'total_tokens' => 12946,
            'prompt_tokens_details' => ['cached_tokens' => 6457],
        ]);
        self::assertSame(12946, $openai->providerTotalTokens);
        self::assertSame(12946, $openai->totalTokens());
        self::assertSame(6457, $openai->cacheReadInputTokens);

        // Gemini generateContent.
        $gemini = Usage::fromProviderPayload([
            'promptTokenCount' => 100,
            'totalTokenCount' => 105,
        ]);
        self::assertSame(105, $gemini->providerTotalTokens);
        self::assertSame(105, $gemini->totalTokens());
    }

    public function testProviderPayloadWithoutATotalStaysUnreported(): void
    {
        // Anthropic's Messages API and Ollama publish no total at all.
        $anthropic = Usage::fromProviderPayload([
            'input_tokens' => 10,
            'output_tokens' => 5,
            'cache_read_input_tokens' => 80,
            'cache_creation_input_tokens' => 20,
        ]);
        self::assertNull($anthropic->providerTotalTokens);
        self::assertSame(15, $anthropic->totalTokens());
        self::assertSame(80, $anthropic->cacheReadInputTokens);
        self::assertSame(20, $anthropic->cacheWriteInputTokens);

        $noTotals = Usage::fromProviderPayload([
            'input_tokens' => 10,
            'output_tokens' => 5,
        ]);
        self::assertNull($noTotals->providerTotalTokens);
        self::assertSame(15, $noTotals->totalTokens());
    }

    public function testNullProviderTotalsAreNotMistakenForZero(): void
    {
        $usage = Usage::fromProviderPayload([
            'prompt_tokens' => 10,
            'completion_tokens' => 5,
            'total_tokens' => null,
        ]);

        self::assertNull($usage->providerTotalTokens);
        self::assertSame(15, $usage->totalTokens());
    }

    // ---------------------------------------------------------------------
    // Accumulation
    // ---------------------------------------------------------------------

    public function testAccumulationSumsProviderTotalsOnlyWhenBothSidesReportedOne(): void
    {
        $sum = (new Usage(10, 5, 80, 20, 115))->plus(new Usage(2, 1, 3, 4, 10));
        self::assertSame(125, $sum->providerTotalTokens);
        self::assertSame(125, $sum->totalTokens());
        self::assertSame(83, $sum->cacheReadInputTokens);
        self::assertSame(24, $sum->cacheWriteInputTokens);

        // A slice that never saw a provider total must not lend the sum one.
        $unknown = (new Usage(10, 5, 80, 20, 115))->plus(new Usage(2, 1, 3, 4));
        self::assertNull($unknown->providerTotalTokens);
        self::assertSame(18, $unknown->totalTokens());
    }

    public function testIsEmptyIdentifiesTheIdentitySeed(): void
    {
        self::assertTrue((new Usage())->isEmpty());
        self::assertTrue((new Usage(0, 0, null, null, 42))->isEmpty());
        self::assertFalse((new Usage(1))->isEmpty());
        self::assertFalse((new Usage(0, 0, 0))->isEmpty());
    }

    // ---------------------------------------------------------------------
    // Upstream convention equivalence
    // ---------------------------------------------------------------------

    public function testAnthropicShapedUsageTakesTheDisjointBranch(): void
    {
        // Upstream anthropic.py: input_tokens excludes the cache, total is all four.
        $usage = new Usage(10, 5, 80, 20, 115);

        self::assertSame(
            110,
            TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens),
        );
    }

    public function testOpenAiShapedUsageTakesTheSubsetBranch(): void
    {
        // Upstream openai.py: prompt_tokens (and therefore inputTokens) includes the cache.
        $usage = new Usage(12936, 10, 6457, null, 12946);

        self::assertSame(
            12936,
            TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens),
        );
    }

    public function testBedrockDisjointPayloadTakesTheDisjointBranch(): void
    {
        // bedrock.py passes `usage` through untouched; cache counters are disjoint from
        // inputTokens and the reported total already includes them.
        $usage = Usage::fromProviderPayload([
            'inputTokens' => 10,
            'outputTokens' => 4,
            'totalTokens' => 5862,
            'cacheReadInputTokens' => 5848,
            'cacheWriteInputTokens' => null,
        ]);

        self::assertSame(5862, $usage->totalTokens());
        self::assertSame(
            5858,
            TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens),
        );
    }

    public function testCacheBearingUsageReconcilesTheFourCounterInvariant(): void
    {
        // The invariant the Graph audit flagged: for a disjoint cache-bearing usage the
        // input + output + cacheRead + cacheWrite counters add up to the total. Subset
        // providers (OpenAI/Gemini) deliberately break it, because their cache is already
        // inside inputTokens and would be counted twice.
        foreach (
            [
                new Usage(10, 5, 80, 20, 115),
                Usage::fromProviderPayload([
                    'inputTokens' => 10,
                    'outputTokens' => 4,
                    'totalTokens' => 5862,
                    'cacheReadInputTokens' => 5848,
                ]),
            ] as $usage
        ) {
            self::assertSame(
                $usage->totalTokens(),
                $usage->inputTokens
                    + $usage->outputTokens
                    + ($usage->cacheReadInputTokens ?? 0)
                    + ($usage->cacheWriteInputTokens ?? 0),
            );
        }
    }

    public function testUsageWithoutAProviderTotalIsTreatedAsSubset(): void
    {
        // No total means no inference is possible, so cached tokens stay unclaimed rather
        // than being double counted into a convention we cannot prove.
        $usage = new Usage(10, 4, 5848, null);

        self::assertSame(10, TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens));
    }

    // ---------------------------------------------------------------------
    // Telemetry
    // ---------------------------------------------------------------------

    public function testContextSizeCountsCacheTokensForADisjointProvider(): void
    {
        $metrics = self::metrics();
        $metrics->startCycle([]);
        $metrics->updateUsage(new Usage(10, 4, 5848, null, 5862));

        self::assertSame(5858, $metrics->latestContextSize());
        self::assertSame(5862, $metrics->projectedContextSize());
    }

    public function testContextSizeStillHonoursTheSubsetConvention(): void
    {
        $metrics = self::metrics();
        $metrics->startCycle([]);
        $metrics->updateUsage(new Usage(12936, 10, 6457, null, 12946));

        self::assertSame(12936, $metrics->latestContextSize());
        self::assertSame(12946, $metrics->projectedContextSize());
    }

    public function testContextSizeFallsBackToTheSubsetBranchWithoutAProviderTotal(): void
    {
        $metrics = self::metrics();
        $metrics->startCycle([]);
        $metrics->updateUsage(new Usage(10, 4, 5848, null));

        self::assertSame(10, $metrics->latestContextSize());
    }

    public function testContextSizeUsesTheLastCycleOnly(): void
    {
        $metrics = self::metrics();
        $metrics->startCycle([]);
        $metrics->updateUsage(new Usage(10, 4, 5848, null, 5862));
        $metrics->startCycle([]);
        $metrics->updateUsage(new Usage(7, 3, 1, null, 11));

        self::assertSame(8, $metrics->latestContextSize());
        self::assertSame(11, $metrics->projectedContextSize());
    }

    public function testSpanInputTokensIncludeDisjointCacheTokens(): void
    {
        $tracer = new InMemoryTracer();
        $span = $tracer->startSpan('chat');

        TelemetryUsage::record($span, new Usage(10, 4, 5848, null, 5862));
        $span->end();

        $attributes = $tracer->spans()[0]->attributes;
        self::assertSame(5858, $attributes['gen_ai.usage.input_tokens']);
        self::assertSame(4, $attributes['gen_ai.usage.output_tokens']);
        self::assertSame(5848, $attributes['gen_ai.usage.cache_read.input_tokens']);
    }

    public function testSpanInputTokensDoNotDoubleCountSubsetCacheTokens(): void
    {
        $tracer = new InMemoryTracer();
        $span = $tracer->startSpan('chat');

        TelemetryUsage::record($span, new Usage(12936, 10, 6457, null, 12946));
        $span->end();

        self::assertSame(12936, $tracer->spans()[0]->attributes['gen_ai.usage.input_tokens']);
    }

    public function testAgentContextSizeCountsCacheTokensForADisjointProvider(): void
    {
        // End-to-end through the event loop: the reported total has to survive the model
        // stream, the cycle accumulation and the AgentResult projection.
        $agent = new Agent(new AgentConfig(new ScriptedModel([$this->textWithUsage(
            new Usage(10, 5, 80, 20, 115),
        )])));
        $result = $agent->invoke('hi');

        self::assertSame(110, $result->contextSize);
        self::assertSame(115, $result->projectedContextSize);
    }

    public function testAgentContextSizeStaysFlatForASubsetProvider(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([$this->textWithUsage(
            new Usage(12936, 10, 6457, null, 12946),
        )])));
        $result = $agent->invoke('hi');

        self::assertSame(12936, $result->contextSize);
        self::assertSame(12946, $result->projectedContextSize);
    }

    public function testAgentContextSizeDoesNotClaimCacheTokensWithoutAProviderTotal(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([$this->textWithUsage(
            new Usage(10, 5, 80, 20),
        )])));
        $result = $agent->invoke('hi');

        self::assertSame(10, $result->contextSize);
        self::assertSame(15, $result->projectedContextSize);
    }

    // ---------------------------------------------------------------------
    // Provider adapters
    // ---------------------------------------------------------------------

    public function testAnthropicAdapterKeepsInputBareAndTotalsFourCounters(): void
    {
        $usage = $this->anthropicUsage([
            'content' => [['type' => 'text', 'text' => 'Answer']],
            'usage' => [
                'input_tokens' => 10,
                'output_tokens' => 5,
                'cache_read_input_tokens' => 80,
                'cache_creation_input_tokens' => 20,
            ],
        ]);

        self::assertSame(10, $usage->inputTokens);
        self::assertSame(5, $usage->outputTokens);
        self::assertSame(80, $usage->cacheReadInputTokens);
        self::assertSame(20, $usage->cacheWriteInputTokens);
        self::assertSame(115, $usage->providerTotalTokens);
        self::assertSame(115, $usage->totalTokens());
        self::assertSame(
            110,
            TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens),
        );
    }

    public function testAnthropicStreamingAdapterTotalsTheMergedCacheCounters(): void
    {
        $usage = $this->anthropicUsage([
            ['type' => 'message_start', 'message' => ['usage' => [
                'input_tokens' => 2,
                'cache_read_input_tokens' => 3,
                'cache_creation_input_tokens' => 4,
            ]]],
            ['type' => 'content_block_start', 'content_block' => ['type' => 'text']],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'hi']],
            ['type' => 'content_block_stop'],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => [
                'output_tokens' => 6,
            ]],
        ], sse: true);

        self::assertSame(2, $usage->inputTokens);
        self::assertSame(15, $usage->totalTokens());
        self::assertSame(9, TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens));
    }

    public function testBedrockAdapterForwardsTheDisjointReportedTotal(): void
    {
        $client = self::client([new Response(
            200,
            ['Content-Type' => 'application/vnd.amazon.eventstream'],
            self::jsonLines([
                ['messageStart' => ['role' => 'assistant']],
                ['contentBlockStart' => ['contentBlockIndex' => 0, 'start' => []]],
                ['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['text' => 'hi']]],
                ['contentBlockStop' => ['contentBlockIndex' => 0]],
                ['messageStop' => ['stopReason' => 'end_turn']],
                ['metadata' => ['usage' => [
                    'inputTokens' => 10,
                    'outputTokens' => 4,
                    'totalTokens' => 5862,
                    'cacheReadInputTokens' => 5848,
                ]]],
            ]),
        )]);
        $model = new BedrockModel(
            modelId: 'anthropic.claude-test',
            region: 'us-west-2',
            accessKeyId: 'AKIAEXAMPLE',
            secretAccessKey: 'secret',
            client: $client,
        );
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream, false);
        $usage = $stream->getReturn()->metadata?->usage;

        self::assertNotNull($usage);
        self::assertSame(10, $usage->inputTokens);
        self::assertSame(4, $usage->outputTokens);
        self::assertSame(5848, $usage->cacheReadInputTokens);
        self::assertSame(5862, $usage->providerTotalTokens);
        self::assertSame(5862, $usage->totalTokens());
        self::assertSame(
            5858,
            TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens),
        );
    }

    public function testOpenAiAdapterForwardsTheSubsetReportedTotal(): void
    {
        $client = self::client([new Response(
            200,
            ['Content-Type' => 'application/json'],
            Json::encode([
                'choices' => [['message' => ['content' => 'hi'], 'index' => 0, 'finish_reason' => 'stop']],
                'usage' => [
                    'prompt_tokens' => 12936,
                    'completion_tokens' => 10,
                    'total_tokens' => 12946,
                    'prompt_tokens_details' => ['cached_tokens' => 6457],
                ],
            ]),
        )]);
        $model = new OpenAIModel('key', 'gpt-4o-mini', $client);
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream, false);
        $usage = $stream->getReturn()->metadata?->usage;

        self::assertNotNull($usage);
        self::assertSame(12936, $usage->inputTokens);
        self::assertSame(6457, $usage->cacheReadInputTokens);
        self::assertSame(12946, $usage->providerTotalTokens);
        self::assertSame(
            12936,
            TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens),
        );
    }

    public function testGeminiAdapterForwardsTotalTokenCount(): void
    {
        $client = self::client([new Response(
            200,
            ['Content-Type' => 'application/json'],
            Json::encode([
                'candidates' => [['content' => ['parts' => [['text' => 'hi']]], 'finishReason' => 'STOP']],
                'usageMetadata' => [
                    'promptTokenCount' => 100,
                    'candidatesTokenCount' => 5,
                    'cachedContentTokenCount' => 80,
                    'totalTokenCount' => 105,
                ],
            ]),
        )]);
        $model = new GeminiModel('key', 'gemini-2.0-flash', $client);
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream, false);
        $usage = $stream->getReturn()->metadata?->usage;

        self::assertNotNull($usage);
        self::assertSame(100, $usage->inputTokens);
        self::assertSame(80, $usage->cacheReadInputTokens);
        self::assertSame(105, $usage->providerTotalTokens);
        // Gemini's promptTokenCount already covers the cache, so this stays subset.
        self::assertSame(
            100,
            TelemetryUsage::totalPromptTokens($usage, $usage->providerTotalTokens),
        );
    }

    /**
     * The stock text script with its metadata event swapped for the given usage.
     *
     * @return list<\Strands\Models\ModelStreamEvent>
     */
    private function textWithUsage(Usage $usage): array
    {
        $events = Events::text('hi');
        array_pop($events);
        $events[] = new ModelMetadataEvent($usage, new Metrics(1.0));

        return $events;
    }

    /**
     * @param array<string, mixed>|list<array<string, mixed>> $payload
     */
    private function anthropicUsage(array $payload, bool $sse = false): Usage
    {
        $body = $sse
            ? implode(
                '',
                array_map(static fn(array $event): string => 'data: ' . Json::encode($event) . "\n\n", $payload),
            )
            : Json::encode($payload);
        $model = new AnthropicModel('key', client: self::client([new Response(200, [], $body)]));
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream, false);
        $usage = $stream->getReturn()->metadata?->usage;
        self::assertNotNull($usage);

        return $usage;
    }

    /** @param list<Response> $responses */
    private static function client(array $responses): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    }

    /** @param list<array<string, mixed>> $events */
    private static function jsonLines(array $events): string
    {
        return implode("\n", array_map(static fn(array $event): string => Json::encode($event), $events));
    }

    private static function metrics(): EventLoopMetrics
    {
        return new EventLoopMetrics(
            new MetricsClient(new InMemoryMeter()),
            static fn(): float => 1638360000.0,
        );
    }
}
