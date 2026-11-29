<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockMantle;
use Strands\Models\BedrockMantleConfig;
use Strands\Models\BedrockModel;
use Strands\Models\ModelCapabilities;
use Strands\Models\ModelInfo;
use Strands\Models\ModelLimits;
use Strands\Models\ModelMetadata;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;

final class CurrentProviderMetadataTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function currentContextLimits(): iterable
    {
        foreach (
            [
            'claude-haiku-5-5',
            'anthropic.claude-haiku-5-5',
            'eu.anthropic.claude-haiku-5-5',
            'global.anthropic.claude-haiku-5-5',
            ] as $modelId
        ) {
            yield $modelId => [$modelId, 1_000_000];
        }
        foreach (['gpt-6-sol', 'gpt-6-luna', 'gpt-6.1-sol'] as $modelId) {
            foreach (['', 'openai.', 'us.openai.', 'global.openai.'] as $prefix) {
                $limit = $modelId === 'gpt-6.1-sol' && $prefix !== '' ? 1_000_000 : 1_050_000;
                yield $prefix . $modelId => [$prefix . $modelId, $limit];
            }
        }
    }

    #[DataProvider('currentContextLimits')]
    public function testCurrentPublishedContextLimits(string $modelId, int $expected): void
    {
        self::assertSame($expected, ModelMetadata::contextWindowLimit($modelId));
    }

    public function testCurrentMetadataFeedsProviderLimitsAndUtilization(): void
    {
        $client = new Client(['handler' => new MockHandler()]);
        $anthropic = new AnthropicModel('test-key', 'claude-haiku-5-5', $client);
        $bedrock = new BedrockModel('eu.anthropic.claude-haiku-5-5', region: 'us-east-1', client: $client, apiKey: 'test-key');
        foreach ([$anthropic, $bedrock] as $model) {
            self::assertSame(1_000_000, $model->contextWindowLimit());
            self::assertSame(0.5, $model->estimateUtilization(500_000));
        }
        foreach (['gpt-6-sol', 'gpt-6-luna', 'gpt-6.1-sol'] as $modelId) {
            foreach ([new OpenAIModel('test-key', $modelId, $client), new OpenAIResponsesModel('test-key', $modelId, $client)] as $model) {
                self::assertSame(1_050_000, $model->contextWindowLimit());
                self::assertSame(0.5, $model->estimateUtilization(525_000));
            }
        }
        self::assertNull(ModelMetadata::contextWindowLimit('gpt-6oss-20b'));
        self::assertNull(ModelMetadata::contextWindowLimit('unknown-model'));
    }

    public function testPublishedAliasesAndUserOverrides(): void
    {
        $known = ModelMetadata::lookup('gpt-6.2-astra-2026-11-04');
        self::assertInstanceOf(ModelInfo::class, $known);
        self::assertSame(1_050_000, $known->limits->contextWindow);
        self::assertSame(128_000, $known->limits->maxOutputTokens);
        self::assertSame('low', $known->capabilities->defaultEffort);
        self::assertSame('message', $known->capabilities->systemPromptPlacement);
        self::assertSame(1_000_000, ModelMetadata::contextWindowLimit('global.anthropic.claude-fable-5-2@20261104-v2:0'));
        self::assertSame(1_048_576, ModelMetadata::contextWindowLimit('mistral-large-latest'));

        $override = new ModelInfo(
            new ModelCapabilities(nativeStructuredOutput: false, acceptedMimeTypes: []),
            new ModelLimits(maxOutputTokens: 10),
        );
        $model = new OpenAIResponsesModel('test-key', 'gpt-6.2-astra', additionalConfig: ['modelInfo' => $override]);
        self::assertSame(1_050_000, $model->contextWindowLimit());
        self::assertSame(10, $model->modelInfo()->limits->maxOutputTokens);
        self::assertFalse($model->modelInfo()->capabilities->nativeStructuredOutput);
        self::assertFalse($model->modelInfo()->capabilities->acceptsMimeType('image/png'));
        self::assertTrue($known->capabilities->acceptsMimeType('Application/PDF; charset=utf-8'));
    }

    public function testProviderOutputLimitsRespectCatalogAndExplicitConfig(): void
    {
        $requests = [];
        $reply = Json::encode(['content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn']);
        $anthropic = new AnthropicModel('key', client: $this->mockClient($requests, $reply));
        iterator_to_array($anthropic->stream([Message::user('hello')]));
        self::assertSame(128_000, Json::decodeObject((string) $requests[0]->getBody())['max_tokens']);

        $anthropic = new AnthropicModel(
            'key',
            'private-model',
            $this->mockClient($requests, $reply),
            ['params' => ['max_tokens' => 321]],
        );
        iterator_to_array($anthropic->stream([Message::user('hello')]));
        self::assertSame(321, Json::decodeObject((string) $requests[1]->getBody())['max_tokens']);

        $bedrock = new BedrockModel('anthropic.claude-3-5-sonnet-20241022-v2:0', apiKey: 'key');
        self::assertSame(8192, $bedrock->formatRequest([Message::user('hello')])['inferenceConfig']['maxTokens']);
        $bedrock->updateConfig(['max_tokens' => null]);
        self::assertArrayNotHasKey('inferenceConfig', $bedrock->formatRequest([Message::user('hello')]));
    }

    public function testAnthropicRequiresAConfiguredLimitForUnknownModels(): void
    {
        $client = new Client(['handler' => new MockHandler()]);
        $model = new AnthropicModel('key', 'private-model', $client);
        $this->expectException(ConfigurationException::class);
        iterator_to_array($model->stream([Message::user('hello')]));
    }

    public function testMediaCompatibilityAppliesToModelInputOnly(): void
    {
        $model = new AgenticScriptedModel([
            Events::toolUse('diagram', 'one', '{}'),
            Events::text('done'),
        ]);
        $model->updateConfig(['modelInfo' => new ModelInfo(new ModelCapabilities(acceptedMimeTypes: ['image/*']))]);
        $document = new DocumentBlock('proposal', 'pdf', ['bytes' => 'mock pdf bytes']);
        $image = new ImageBlock('png', ['bytes' => 'mock image bytes']);
        $agent = new Agent(new AgentConfig($model, tools: [
            new \Strands\Tools\FunctionTool(
                'diagram',
                'Return sample media.',
                ['type' => 'object'],
                static fn(): array => [$document, $image],
            ),
        ]));

        $result = $agent->invoke([$document, $image]);
        self::assertSame([$document, $image], $result->messages[0]->content);
        $sent = $model->inputs[1];
        $placeholder = '[document "proposal" omitted: this model can\'t read application/pdf]';
        self::assertSame($placeholder, $sent[0]->content[0]->toArray()['text']);
        self::assertSame($image, $sent[0]->content[1]);
        self::assertInstanceOf(ToolResultBlock::class, $sent[2]->content[0]);
        self::assertSame($placeholder, $sent[2]->content[0]->content[0]->toArray()['text']);
        self::assertSame($image, $sent[2]->content[0]->content[1]);
        self::assertInstanceOf(ToolResultBlock::class, $result->messages[2]->content[0]);
        self::assertSame([$document, $image], $result->messages[2]->content[0]->content);
    }

    /** @return iterable<string, array{string, string}> */
    public static function mantleModelPaths(): iterable
    {
        foreach (
            [
            'openai.gpt-6.1-sol',
            'openai.gpt-6.2-unreleased',
            'openai.gpt-6-sol',
            'openai.gpt-6-luna',
            'openai.gpt-6-astra',
            'openai.gpt-5.6-terra',
            'xai.grok-4.9',
            'google.gemma-4-26b-a4b',
            ] as $modelId
        ) {
            yield $modelId => [$modelId, '/openai/v1'];
        }
        foreach (
            [
            'openai.gpt-6oss-20b',
            'openai.gpt-7-preview',
            'openai.gpt-oss-120b',
            'google.gemma-3-27b-it',
            'xai.grok-5',
            'gpt-6.1-sol',
            ] as $modelId
        ) {
            yield $modelId => [$modelId, '/v1'];
        }
    }

    #[DataProvider('mantleModelPaths')]
    public function testMantleRoutesOnlyTheVerifiedModelLines(string $modelId, string $expected): void
    {
        self::assertSame($expected, BedrockMantle::basePath($modelId, 'bedrock-mantle'));
        self::assertSame('/openai/v1', BedrockMantle::basePath($modelId, 'bedrock-runtime'));
    }

    public function testMantleChatAndResponsesUseTheDotSeparatedGpt6PathOnTheWire(): void
    {
        $mantle = new BedrockMantleConfig(region: 'us-east-1', bearerToken: 'mantle-test-token');
        foreach (['chat', 'responses'] as $api) {
            $requests = [];
            $payload = $api === 'chat'
                ? ['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']]]
                : ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'ok']]]]];
            $client = $this->mockClient($requests, Json::encode($payload));
            $model = $api === 'chat'
                ? new OpenAIModel(modelId: 'openai.gpt-6.1-sol', client: $client, additionalConfig: ['streaming' => false], bedrockMantle: $mantle)
                : new OpenAIResponsesModel(modelId: 'openai.gpt-6.1-sol', client: $client, additionalConfig: ['streaming' => false], bedrockMantle: $mantle);
            iterator_to_array($model->stream([Message::user('Hello')]));
            self::assertCount(1, $requests);
            self::assertSame('/openai/v1/' . ($api === 'chat' ? 'chat/completions' : 'responses'), $requests[0]->getUri()->getPath());
            self::assertSame('Bearer mantle-test-token', $requests[0]->getHeaderLine('Authorization'));
            self::assertSame('openai.gpt-6.1-sol', Json::decodeObject((string) $requests[0]->getBody())['model']);
        }
    }

    /** @param list<RequestInterface> $requests */
    private function mockClient(array &$requests, string $body): Client
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $body)]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        return new Client(['handler' => $stack]);
    }
}
