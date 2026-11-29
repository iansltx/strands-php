<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Agent\StateStore;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\CacheConfig;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\StreamOptions;
use Strands\Support\Json;

final class CurrentOpenAIResponsesCachingTest extends TestCase
{
    public function testStatelessGpt62PlacesSystemTextBeforeTheCheckpointsAndToolOutputBeforeTheDynamicTail(): void
    {
        $body = self::request('gpt-6.2-sol', [
            'cacheConfig' => new CacheConfig(ttl: '12h', messagesTtl: '30m'),
        ], [
            Message::user('durable question'),
            Message::assistant(new ToolUseBlock('lookup', 'call-id', ['key' => 'value'])),
            Message::user([
                new ToolResultBlock('call-id', 'success', [new TextBlock('tool response')]),
                new TextBlock('dynamic text'),
            ]),
        ], new StreamOptions(
            systemPrompt: [new TextBlock('System '), new CachePointBlock(), new TextBlock('rules.')],
            sessionId: 'session-123',
            dynamicTrailingBlocks: 1,
        ));

        $input = $body['input'];
        $point = ['mode' => 'explicit', 'ttl' => '30m'];
        self::assertArrayNotHasKey('instructions', $body);
        self::assertSame(['role' => 'developer', 'content' => [['type' => 'input_text', 'text' => 'System rules.']]], $input[0]);
        self::assertSame($point, $input[1]['content'][0]['prompt_cache_breakpoint']);
        self::assertSame('function_call', $input[2]['type']);
        self::assertSame('function_call_output', $input[3]['type']);
        self::assertSame('call-id', $input[3]['call_id']);
        self::assertSame([['type' => 'input_text', 'text' => 'tool response', 'prompt_cache_breakpoint' => $point]], $input[3]['output']);
        self::assertSame(['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'dynamic text']]], $input[4]);
        self::assertSame(['mode' => 'explicit', 'ttl' => '12h'], $body['prompt_cache_options']);
        self::assertSame('strands-session-123', $body['prompt_cache_key']);
        self::assertArrayNotHasKey('prompt_cache_retention', $body);
    }

    public function testStatefulGpt62KeepsTopLevelInstructionsAndExistingResponseId(): void
    {
        $state = new StateStore();
        $state->set('response_id', 'resp_previous');
        $body = self::request('gpt-6.2-astra', ['stateful' => true, 'cacheConfig' => new CacheConfig()], [Message::user('task')], new StreamOptions(
            systemPrompt: 'system message',
            modelState: $state,
        ));

        self::assertSame('system message', $body['instructions']);
        self::assertSame('resp_previous', $body['previous_response_id']);
        self::assertTrue($body['store']);
        self::assertSame('user', $body['input'][0]['role']);
        self::assertArrayNotHasKey('include', $body);
    }

    public function testCacheBoundaryCanFollowMediaAndKeepDynamicTextInTheSameUserMessage(): void
    {
        $body = self::request('gpt-5.6', ['cacheConfig' => new CacheConfig()], [Message::user([
            new TextBlock('durable'),
            new ImageBlock('png', ['bytes' => 'pixels']),
            new TextBlock('temporary'),
        ])], new StreamOptions(systemPrompt: 'system', dynamicTrailingBlocks: 1));

        self::assertSame('system', $body['instructions']);
        self::assertCount(1, $body['input']);
        $parts = $body['input'][0]['content'];
        self::assertArrayNotHasKey('prompt_cache_breakpoint', $parts[0]);
        self::assertSame('input_image', $parts[1]['type']);
        self::assertSame(['mode' => 'explicit'], $parts[1]['prompt_cache_breakpoint']);
        self::assertSame(['type' => 'input_text', 'text' => 'temporary'], $parts[2]);
    }

    public function testNativeInputAndCacheOptionsStayUnderCallerControl(): void
    {
        $input = [['role' => 'user', 'content' => 'native input']];
        $body = self::request('gpt-6.2-sol', [
            'cacheConfig' => new CacheConfig(ttl: '30m'),
            'params' => [
                'input' => $input,
                'prompt_cache_options' => ['mode' => 'implicit'],
                'extra_body' => ['prompt_cache_options' => ['ttl' => '12h']],
            ],
        ], [Message::user('unused')], new StreamOptions(systemPrompt: 'system'));

        self::assertSame($input, $body['input']);
        self::assertSame('system', $body['instructions']);
        self::assertSame(['ttl' => '12h', 'mode' => 'implicit'], $body['prompt_cache_options']);
        self::assertArrayNotHasKey('extra_body', $body);
    }

    public function testMessageCacheOptOutAndLegacyModelsKeepImplicitRouting(): void
    {
        $cache = CacheConfig::from(['cacheKey' => 'routing-key', 'messagesTTL' => false]);
        self::assertNotNull($cache);
        self::assertFalse($cache->messagesTtl);
        self::assertFalse($cache->toArray()['messagesTtl'] ?? null);
        $disabled = self::request('gpt-5.6', ['cacheConfig' => $cache], [Message::user('task')]);
        self::assertArrayNotHasKey('prompt_cache_options', $disabled);
        self::assertArrayNotHasKey('prompt_cache_breakpoint', $disabled['input'][0]['content'][0]);
        self::assertSame('routing-key', $disabled['prompt_cache_key']);

        $legacy = self::request('gpt-4.1-mini', ['cacheConfig' => new CacheConfig(ttl: '24h')], [Message::user('task')]);
        self::assertSame('24h', $legacy['prompt_cache_retention']);
        self::assertArrayNotHasKey('prompt_cache_breakpoint', $legacy['input'][0]['content'][0]);
    }

    /**
     * @param array<string, mixed> $config
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private static function request(string $modelId, array $config, array $messages, ?StreamOptions $options = null): array
    {
        $requests = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"output":[]}')]));
        $stack->push(Middleware::tap(static function (RequestInterface $request) use (&$requests): void {
            $requests[] = $request;
        }));
        $model = new OpenAIResponsesModel('test-key', $modelId, new Client(['handler' => $stack]), $config);
        iterator_to_array($model->stream($messages, $options), false);

        return Json::decodeObject((string) $requests[0]->getBody());
    }
}
