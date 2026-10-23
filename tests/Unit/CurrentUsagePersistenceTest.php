<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Models\Metrics;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\Usage;
use Strands\MultiAgent\GraphBuilder;
use Strands\Support\Json;
use Strands\Telemetry\TelemetryUsage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class CurrentUsagePersistenceTest extends TestCase
{
    /** @return iterable<string, array{Usage, int}> */
    public static function cacheConventions(): iterable
    {
        yield 'disjoint Bedrock or Anthropic' => [new Usage(10, 5, 80, 20, 115), 110];
        yield 'subset OpenAI or Gemini' => [new Usage(100, 5, 80, 20, 105), 100];
        yield 'explicit zero' => [new Usage(0, 0, 0, 0, 0), 0];
    }

    #[DataProvider('cacheConventions')]
    public function testCanonicalJsonRetainsReportedTotalsAndContextSizing(Usage $original, int $promptTokens): void
    {
        $restored = Usage::fromArray(Json::decodeObject(Json::encode($original)));

        self::assertSame($original->providerTotalTokens, $restored->providerTotalTokens);
        self::assertSame($original->totalTokens(), $restored->totalTokens());
        self::assertSame($original->toArray(), $restored->toArray());
        self::assertSame($promptTokens, TelemetryUsage::totalPromptTokens($restored, $restored->providerTotalTokens));
        self::assertSame($promptTokens, TelemetryUsage::totalPromptTokens($restored));
    }

    public function testLegacyPayloadWithoutTotalStillUsesInputPlusOutput(): void
    {
        $usage = Usage::fromArray(['inputTokens' => 10, 'outputTokens' => 5, 'cacheReadInputTokens' => 80]);

        self::assertNull($usage->providerTotalTokens);
        self::assertSame(15, $usage->totalTokens());
    }

    public function testEmptyUsageIsAnIdentityOnEitherSide(): void
    {
        $usage = new Usage(10, 5, 80, 20, 115);

        self::assertSame($usage, (new Usage())->plus($usage));
        self::assertSame($usage, $usage->plus(new Usage()));
        $totalOnly = new Usage(providerTotalTokens: 42);
        self::assertSame(45, $totalOnly->plus(new Usage(1, 2, providerTotalTokens: 3))->totalTokens());
    }

    public function testRoundTrippedTotalsContinueAccumulatingInsteadOfBeingRecomputed(): void
    {
        $saved = Usage::fromArray((new Usage(10, 5, 80, 20, 115))->toArray());
        $sum = $saved->plus(new Usage(2, 1, 3, 4, 10));

        self::assertSame(125, $sum->totalTokens());
        self::assertSame(12, $sum->inputTokens);
        self::assertSame(6, $sum->outputTokens);
        self::assertSame(83, $sum->cacheReadInputTokens);
        self::assertSame(24, $sum->cacheWriteInputTokens);
        self::assertSame($sum->toArray(), Usage::fromArray($sum->toArray())->toArray());
    }

    public function testGraphStateRestorationRetainsAccumulatedProviderTotal(): void
    {
        $events = Events::text('done');
        array_pop($events);
        $events[] = new ModelMetadataEvent(new Usage(10, 5, 80, 20, 115), new Metrics(1.0));
        $graph = GraphBuilder::create()
            ->addNode('worker', new Agent(new AgentConfig(new ScriptedModel([$events]))))
            ->build();
        $result = $graph->run('work');
        self::assertSame(115, $result->accumulatedUsage()->totalTokens());
        $state = Json::decodeObject(Json::encode($graph->serializeState($result)));
        $restored = GraphBuilder::create()
            ->addNode('worker', new Agent(new AgentConfig(new ScriptedModel([]))))
            ->build();
        // Totals survive a resumable checkpoint, not a terminal snapshot (which resets).
        $state['status'] = 'executing';
        $state['nextNodesToExecute'] = ['worker'];
        $restored->deserializeState($state);
        $resaved = $restored->serializeState();

        self::assertSame(115, $resaved['accumulatedUsage']['totalTokens']);
        self::assertSame(10, $resaved['accumulatedUsage']['inputTokens']);
        self::assertSame(80, $resaved['accumulatedUsage']['cacheReadInputTokens']);
    }
}
