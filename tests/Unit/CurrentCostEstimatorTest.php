<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentEvent;
use Strands\Agent\AgentResult;
use Strands\Agent\InvocationContext;
use Strands\Agent\InvokeOptions;
use Strands\Agent\ModelUsage;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockInvokeModelConfig;
use Strands\Models\BedrockMantleConfig;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\Usage;
use Strands\MultiAgent\GraphBuilder;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\VendedPlugins\CostEstimator\CostEstimateEvent;
use Strands\VendedPlugins\CostEstimator\GenAIPricesEstimator;
use Strands\VendedPlugins\CostEstimator\ModelPrice;

final class CurrentCostEstimatorTest extends TestCase
{
    #[DataProvider('cacheConventions')]
    public function testCachesAreChargedOnceAndProviderSpecificPricesWin(Usage $usage): void
    {
        $provider = new ModelPrice('custom', 3, 15, 0.3, 3.75, 'bedrock');
        $generic = new ModelPrice('custom', 20, 30);
        $request = InvocationContext::resolve();
        $request->recordUsage($usage, 'bedrock', 'custom');
        $estimator = new GenAIPricesEstimator([$generic, $provider]);
        $estimate = $estimator->estimate($request);

        self::assertSame(0.0138, $estimate->totalUsd);
        self::assertSame($provider, $estimate->models[0]->price);
        self::assertSame('user', $estimate->models[0]->priceSource);
        self::assertSame([], $estimate->unpriced());
        $other = $estimator->estimate([new ModelUsage('other', 'custom', $usage)]);
        self::assertSame(0.183, $other->totalUsd);
        self::assertSame($generic, $other->models[0]->price);
    }

    /** @return iterable<string, array{Usage}> */
    public static function cacheConventions(): iterable
    {
        yield 'included in input' => [new Usage(9000, 100, 6000, 2000, 9100)];
        yield 'separate from input' => [new Usage(1000, 100, 6000, 2000, 9100)];
    }

    public function testBundledPricesMatchProviderAliasesAndDatedModelIds(): void
    {
        $usage = new Usage(1000, 200);
        $estimate = (new GenAIPricesEstimator())->estimate([
            new ModelUsage('openai', 'gpt-4o-20240806', $usage),
            new ModelUsage('bedrock', 'us.amazon.nova-lite-v1:0', $usage),
            new ModelUsage('litellm', 'anthropic/claude-sonnet-4-6', $usage),
            new ModelUsage('litellm', 'gpt-4o', $usage),
            new ModelUsage('google', 'gemini-2.5-pro', $usage),
            new ModelUsage('sagemaker', 'private-endpoint', $usage),
        ]);

        self::assertNull($estimate->totalUsd);
        self::assertSame(['private-endpoint'], array_map(static fn ($model): ?string => $model->modelId, $estimate->unpriced()));
        self::assertSame('genai-prices:openai/gpt-4o', $estimate->models[0]->priceSource);
        self::assertSame(0.0045, $estimate->models[0]->costUsd);
        self::assertSame('genai-prices:aws/amazon.nova-lite-v1:0', $estimate->models[1]->priceSource);
        self::assertSame('genai-prices:anthropic/claude-sonnet-4-6', $estimate->models[2]->priceSource);
        self::assertSame('genai-prices:openai/gpt-4o', $estimate->models[3]->priceSource);
        $googlePrice = $estimate->models[4]->price;
        self::assertNotNull($googlePrice);
        self::assertSame(1.25, $googlePrice->inputPerMillion);
        self::assertSame(0.125, $googlePrice->cacheReadPerMillion);
    }

    public function testPluginStreamsRunningAndPerCallEstimatesWithNestedUsage(): void
    {
        $main = new ScriptedModel([
            [...Events::toolUse('delegate', 'delegate-1', '{}'), new ModelMetadataEvent(new Usage(10, 5))],
            Events::text('done'),
        ]);
        $small = new ScriptedModel([Events::text('nested')]);
        $small->updateConfig(['modelId' => 'small']);
        $child = new Agent(new AgentConfig($small));
        $plugin = new GenAIPricesEstimator([new ModelPrice('scripted', 1, 2), new ModelPrice('small', 3, 4)]);
        $parent = new Agent(new AgentConfig($main, tools: [FunctionTool::fromCallable(static function (ToolContext $context) use ($child): string {
            return $child->invoke('child task', new InvokeOptions(invocationContext: InvocationContext::auxiliary($context->invocationContext)))->text();
        }, 'delegate')], plugins: [$plugin]));

        $stream = $parent->stream('parent task');
        $estimates = [];
        foreach ($stream as $event) {
            if ($event instanceof AgentEvent && $event->type === 'cost_estimate') {
                self::assertInstanceOf(CostEstimateEvent::class, $event->data);
                if ($estimates === []) {
                    self::assertSame(0, $small->calls);
                }
                $estimates[] = $event->data;
            }
        }
        $result = $stream->getReturn();

        self::assertSame('done', $result->text());
        self::assertCount(2, $estimates);
        self::assertSame(0.00002, $estimates[0]->modelCall->costUsd);
        self::assertSame(0.00002, $estimates[0]->costEstimate->totalUsd);
        self::assertSame(0.000008, $estimates[1]->modelCall->costUsd);
        self::assertEqualsWithDelta(0.000046, $estimates[1]->costEstimate->totalUsd, 1e-12);
        self::assertSame(['scripted', 'small'], array_map(static fn ($model): ?string => $model->modelId, $estimates[1]->costEstimate->models));
        self::assertEquals($estimates[1]->costEstimate, $plugin->estimate($result));
    }

    public function testAcceptsGraphResultsAndReportsUnavailableContext(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));
        $graph = (new GraphBuilder())->addNode('work', $agent)->setEntryPoint('work')->build();
        $price = new GenAIPricesEstimator([new ModelPrice('scripted', 1, 1)]);
        self::assertSame(0.000005, $price->estimate($graph->run('go'))->totalUsd);
        $missing = $price->estimate(new AgentResult(Message::assistant('saved'), StopReason::EndTurn, []));
        self::assertNull($missing->totalUsd);
        self::assertSame([], $missing->models);
    }

    public function testAttributesUsageToTheActualOpenAiEndpointAndAnthropicBedrockClient(): void
    {
        $external = new Client(['base_uri' => 'https://proxy.example.test']);
        $runtime = new Client(['base_uri' => 'https://bedrock-runtime-fips.us-east-1.amazonaws.com']);
        self::assertSame('openai', (new OpenAIModel('key'))->providerName());
        self::assertNull((new OpenAIModel('key', client: $external))->providerName());
        self::assertSame('bedrock', (new OpenAIResponsesModel('key', client: $runtime))->providerName());
        self::assertSame('bedrock', (new OpenAIModel(bedrockMantle: new BedrockMantleConfig(region: 'us-west-2')))->providerName());
        self::assertSame('bedrock', (new AnthropicModel(bedrock: new BedrockInvokeModelConfig()))->providerName());
        self::assertSame('anthropic', (new AnthropicModel('key'))->providerName());
    }

    public function testRejectsInvalidAndDuplicateRates(): void
    {
        try {
            new ModelPrice('custom', INF, 1);
            self::fail('Infinite rates must be rejected.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('finite', $error->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        new GenAIPricesEstimator([new ModelPrice('custom', 0, 1), new ModelPrice('custom', 2, 3)]);
    }
}
