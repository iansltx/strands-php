<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Messages\CachePointBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Models\BedrockModel;
use Strands\Models\CacheConfig;
use Strands\Models\Model;
use Strands\Models\MistralModel;
use Strands\Models\LlamaCppModel;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final class UpstreamProviderCachingTest extends TestCase
{
    public function testCacheConfigHydratesBooleanSectionsAndExplicitOptOut(): void
    {
        $cache = CacheConfig::from(['cache_key' => false, 'tools_ttl' => false, 'system_prompt_ttl' => false, 'ttl' => '1h']);
        self::assertNotNull($cache);
        self::assertFalse($cache->toolsTtl);
        self::assertFalse($cache->systemPromptTtl);
        self::assertNull($cache->resolvedCacheKey('session'));
        self::assertNull($cache->ttlForTools());
        self::assertSame(false, $cache->toArray()['cacheKey'] ?? null);
        self::assertSame($cache->toArray(), $cache->jsonSerialize());
        $inherited = new CacheConfig(ttl: '1h', toolsTtl: true, systemPromptTtl: '5m');
        self::assertSame('1h', $inherited->ttlForTools());
        self::assertSame('5m', $inherited->ttlForSystem());
        self::assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $inherited->toAnthropicCacheControl());
        self::assertSame(['cachePoint' => ['type' => 'default']], (new CacheConfig(ttl: ''))->toBedrockCachePoint());
    }

    public function testInvalidCacheKeyRejects(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CacheConfig::from(['cacheKey' => true]);
    }

    public function testInvalidCacheSectionRejects(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CacheConfig::from(['tools_ttl' => 5]);
    }

    public function testOpenAIChatUsesSessionRoutingKeyAndRetention(): void
    {
        $history = [];
        $model = new OpenAIModel(
            'key',
            client: $this->client($history, '{"choices":[{"message":{"content":"ok"}}]}'),
            additionalConfig: ['cacheConfig' => new CacheConfig(ttl: '24h')]
        );
        $body = $this->request($model, [Message::user('hi')], new StreamOptions(sessionId: 'session'), $history);
        self::assertSame('strands-session', $body['prompt_cache_key']);
        self::assertSame('24h', $body['prompt_cache_retention']);
    }

    public function testResponsesExplicitParamsOverrideCacheConfig(): void
    {
        $history = [];
        $model = new OpenAIResponsesModel('key', client: $this->client($history, '{"output":[]}'), additionalConfig: [
            'cache_config' => ['cache_key' => 'configured', 'ttl' => '24h'],
            'params' => ['prompt_cache_key' => 'override', 'prompt_cache_retention' => 'in_memory'],
        ]);
        $body = $this->request($model, [Message::user('hi')], new StreamOptions(sessionId: 'session'), $history);
        self::assertSame('override', $body['prompt_cache_key']);
        self::assertSame('in_memory', $body['prompt_cache_retention']);
    }

    public function testCacheKeyOptOutAndUnsupportedRetentionEmitNoFields(): void
    {
        $history = [];
        $model = new OpenAIResponsesModel(
            'key',
            client: $this->client($history, '{"output":[]}'),
            additionalConfig: ['cacheConfig' => new CacheConfig(ttl: '5m', cacheKey: false)]
        );
        $body = $this->request($model, [Message::user('hi')], new StreamOptions(sessionId: 'session'), $history);
        self::assertArrayNotHasKey('prompt_cache_key', $body);
        self::assertArrayNotHasKey('prompt_cache_retention', $body);
    }

    public function testMistralRoutesCacheKeyWithoutUnsupportedRetention(): void
    {
        $history = [];
        $model = new MistralModel(
            'key',
            client: $this->client($history, '{"choices":[{"message":{"content":"ok"}}]}'),
            additionalConfig: ['cacheConfig' => new CacheConfig(ttl: '24h', cacheKey: 'mistral-key')]
        );
        $body = $this->request($model, [Message::user('hi')], null, $history);
        self::assertSame('mistral-key', $body['prompt_cache_key']);
        self::assertArrayNotHasKey('prompt_cache_retention', $body);
    }

    public function testLlamaCppAcceptsCacheConfigWithoutSendingUnsupportedFields(): void
    {
        $history = [];
        $model = new LlamaCppModel(
            client: $this->client($history, '{"choices":[{"message":{"content":"ok"}}]}'),
            additionalConfig: ['cacheConfig' => new CacheConfig(ttl: '24h', cacheKey: 'unsupported')]
        );
        $body = $this->request($model, [Message::user('hi')], null, $history);
        self::assertArrayNotHasKey('prompt_cache_key', $body);
        self::assertArrayNotHasKey('prompt_cache_retention', $body);
    }

    public function testBedrockExplicitToolOptOutSupersedesLegacyAndSystemOptOut(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig(toolsTtl: false, systemPromptTtl: false),
            'cacheTools' => 'default']);
        $body = $this->request($model, [Message::user('hi')], new StreamOptions(
            systemPrompt: 'system',
            toolSpecs: [new ToolSpec('lookup', 'Look up.')]
        ), $history);
        self::assertCount(1, $body['toolConfig']['tools']);
        self::assertSame([['text' => 'system']], $body['system']);
        self::assertCount(2, $body['messages'][0]['content']);
    }

    public function testBedrockImplicitCachingDoesNotAddExplicitCachePoints(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig(toolsTtl: true), 'cacheTools' => 'default'], 'openai.gpt-5.5');
        $body = $this->request($model, [Message::user('hi')], new StreamOptions(
            systemPrompt: 'system',
            toolSpecs: [new ToolSpec('lookup', 'Look up.')]
        ), $history);
        self::assertCount(1, $body['toolConfig']['tools']);
        self::assertSame([['text' => 'system']], $body['system']);
        self::assertSame([['text' => 'hi']], $body['messages'][0]['content']);
    }

    public function testBedrockCanDisableMessageCachingWithSystemCachingEnabled(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig(messagesTtl: false)]);
        $body = $this->request($model, [Message::user('task')], new StreamOptions(systemPrompt: 'system'), $history);

        self::assertArrayHasKey('cachePoint', $body['system'][1]);
        self::assertSame([['text' => 'task']], $body['messages'][0]['content']);
    }

    public function testBedrockKeepsPlacedBoundaryAndStripsOlderAndExtraPoints(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig(ttl: '1h')]);
        $body = $this->request($model, [
            Message::user([new TextBlock('old'), new CachePointBlock()]),
            Message::user([new TextBlock('prefix'), new CachePointBlock(ttl: '5m'), new TextBlock('tail'), new CachePointBlock()]),
        ], null, $history);
        self::assertSame([['text' => 'old']], $body['messages'][0]['content']);
        self::assertSame([['text' => 'prefix'], ['cachePoint' => ['type' => 'default', 'ttl' => '1h']],
            ['text' => 'tail']], $body['messages'][1]['content']);
    }

    public function testBedrockCachePointPrecedesNonPdfDocumentsAndDynamicTail(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig()]);
        $body = $this->request($model, [Message::user([new TextBlock('prefix'),
            new DocumentBlock('note', 'txt', ['bytes' => 'text'])])], null, $history);
        self::assertArrayHasKey('cachePoint', $body['messages'][0]['content'][1]);
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig()]);
        $body = $this->request(
            $model,
            [Message::user([new TextBlock('prefix'), new TextBlock('dynamic')])],
            new StreamOptions(dynamicTrailingBlocks: 1),
            $history
        );
        self::assertSame(
            [['text' => 'prefix'], ['cachePoint' => ['type' => 'default']], ['text' => 'dynamic']],
            $body['messages'][0]['content']
        );
    }

    public function testBedrockLeadingDocumentCannotReceiveAutomaticCachePoint(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig()]);
        $body = $this->request($model, [Message::user(new DocumentBlock('note', 'txt', ['bytes' => 'text']))], null, $history);
        self::assertCount(1, $body['messages'][0]['content']);
    }

    public function testBedrockCachesALeadingNonPdfDocumentWhenTextFollowsIt(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig()]);
        $body = $this->request($model, [Message::user([
            new DocumentBlock('note', 'txt', ['bytes' => 'text']),
            new TextBlock('read these notes'),
        ])], null, $history);

        self::assertArrayHasKey('document', $body['messages'][0]['content'][0]);
        self::assertSame(['text' => 'read these notes'], $body['messages'][0]['content'][1]);
        self::assertSame(['cachePoint' => ['type' => 'default']], $body['messages'][0]['content'][2]);
    }

    public function testBedrockSystemContentPreservesHandPlacedCachePointAndTtl(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig(ttl: '1h', toolsTtl: true)]);
        $body = $this->request($model, [Message::user('hi')], new StreamOptions(systemPrompt: [new TextBlock('system'),
            new CachePointBlock()], toolSpecs: [new ToolSpec('lookup', 'Look up.')]), $history);
        self::assertSame([['text' => 'system'], ['cachePoint' => ['type' => 'default', 'ttl' => '1h']]], $body['system']);
        self::assertCount(2, $body['toolConfig']['tools']);
    }

    public function testInheritedSystemTtlDoesNotExceedEarlierToolsSection(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig(ttl: '1h', toolsTtl: '5m')]);
        $body = $this->request($model, [Message::user('hi')], new StreamOptions(
            systemPrompt: 'system',
            toolSpecs: [new ToolSpec('lookup', 'Look up.')]
        ), $history);
        self::assertSame(['type' => 'default'], $body['system'][1]['cachePoint']);
        self::assertSame(['type' => 'default', 'ttl' => '5m'], $body['toolConfig']['tools'][1]['cachePoint']);
    }

    public function testDynamicBoundaryMovesBeforePrecedingNonPdfDocument(): void
    {
        $history = [];
        $model = $this->bedrock($history, ['cacheConfig' => new CacheConfig()]);
        $body = $this->request(
            $model,
            [Message::user([new TextBlock('prefix'),
            new DocumentBlock('note', 'txt', ['bytes' => 'text']), new TextBlock('dynamic')])],
            new StreamOptions(dynamicTrailingBlocks: 1),
            $history
        );
        self::assertArrayHasKey('cachePoint', $body['messages'][0]['content'][1]);
        self::assertArrayHasKey('document', $body['messages'][0]['content'][2]);
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @param array<string, mixed> $config
     */
    private function bedrock(array &$history, array $config, string $modelId = 'anthropic.claude-test'): BedrockModel
    {
        return new BedrockModel(
            $modelId,
            accessKeyId: 'key',
            secretAccessKey: 'secret',
            client: $this->client($history, '{"output":{"message":{"content":[]}},"stopReason":"end_turn"}'),
            additionalConfig: $config
        );
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private function client(array &$history, string $response): Client
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $response)]));
        $stack->push(static function (callable $handler) use (&$history): callable {
            return static function (RequestInterface $request, array $options) use ($handler, &$history): PromiseInterface {
                $history[] = ['request' => $request];

                return $handler($request, $options);
            };
        });

        return new Client(['handler' => $stack]);
    }

    /**
     * @param list<Message> $messages
     * @param array<int, array<string, mixed>> $history
     * @return array<string, mixed>
     */
    private function request(Model $model, array $messages, ?StreamOptions $options, array &$history): array
    {
        iterator_to_array($model->stream($messages, $options));

        return Json::decodeObject((string) $history[0]['request']->getBody());
    }
}
