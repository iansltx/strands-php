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
use Strands\Messages\CachePointBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\CacheConfig;
use Strands\Models\LiteLLMModel;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final class CurrentLiteLLMTest extends TestCase
{
    public function testPlacesCachePointsOnTheDurableToolResultAndKeepsAllRepliesAdjacent(): void
    {
        $body = self::request('litellm_proxy/anthropic/claude-sonnet-4-6', [
            'cacheConfig' => new CacheConfig(ttl: '5m', toolsTtl: '1h', systemPromptTtl: '1h'),
        ], [
            Message::user([new TextBlock('first'), new CachePointBlock(ttl: '1h')]),
            Message::assistant('second'),
            Message::user([new TextBlock('third'), new CachePointBlock()]),
            Message::assistant([new ToolUseBlock('lookup', 'durable', []), new ToolUseBlock('lookup', 'dynamic', [])]),
            Message::user([
                new ToolResultBlock('durable', 'success', [new TextBlock('first result'), new ImageBlock('png', ['bytes' => 'png'])]),
                new ToolResultBlock('dynamic', 'success', [new TextBlock('second result')]),
                new TextBlock('injected tail'),
            ]),
        ], new StreamOptions(
            systemPrompt: [new TextBlock('stable system'), new CachePointBlock(), new TextBlock('system tail')],
            toolSpecs: [new ToolSpec('lookup', 'Look up records.')],
            sessionId: 'chat',
            dynamicTrailingBlocks: 2,
        ));

        $long = ['type' => 'ephemeral', 'ttl' => '1h'];
        $short = ['type' => 'ephemeral', 'ttl' => '5m'];
        $wire = $body['messages'];
        self::assertSame($long, $body['tools'][0]['cache_control']);
        self::assertSame($long, $wire[0]['content'][0]['cache_control']);
        self::assertArrayNotHasKey('cache_control', $wire[0]['content'][1]);
        self::assertSame($short, $wire[1]['content'][0]['cache_control']);
        self::assertArrayNotHasKey('cache_control', $wire[3]['content'][0]);
        self::assertSame(['system', 'user', 'assistant', 'user', 'assistant', 'tool', 'tool', 'user', 'user'], array_column($wire, 'role'));
        self::assertSame('durable', $wire[5]['tool_call_id']);
        self::assertSame($short, $wire[5]['content'][1]['cache_control']);
        self::assertSame('dynamic', $wire[6]['tool_call_id']);
        self::assertSame('second result', $wire[6]['content']);
        self::assertSame('injected tail', $wire[8]['content']);
        self::assertArrayNotHasKey('prompt_cache_key', $body);
    }

    public function testBedrockStepsOverNonPdfDocumentsAndMergesTheUncachedTail(): void
    {
        $body = self::request('bedrock/global.anthropic.claude-sonnet-4-6', [
            'cacheConfig' => new CacheConfig(systemPromptTtl: false),
        ], [Message::user([
            new TextBlock('question'),
            new DocumentBlock('doc', 'txt', ['text' => 'document contents']),
            new TextBlock('temporary suffix'),
        ])], new StreamOptions(systemPrompt: 'system', dynamicTrailingBlocks: 1));

        self::assertSame([
            ['role' => 'system', 'content' => [['type' => 'text', 'text' => 'system']]],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'question', 'cache_control' => ['type' => 'ephemeral']],
                ['type' => 'text', 'text' => 'document contentstemporary suffix'],
            ]],
        ], $body['messages']);
    }

    #[DataProvider('routes')]
    public function testCacheRoutingRespectsBackendAndGatewayMode(
        string $model,
        string $strategy,
        bool $marks,
        bool $sendsRoutingKey,
    ): void {
        $body = self::request($model, ['cacheConfig' => new CacheConfig(strategy: $strategy)], [
            Message::user([new TextBlock('question'), new CachePointBlock()]),
        ], new StreamOptions(systemPrompt: 'system', sessionId: 'chat'));

        self::assertSame($marks, isset($body['messages'][1]['content'][0]['cache_control']));
        self::assertSame($sendsRoutingKey ? 'strands-chat' : null, $body['prompt_cache_key'] ?? null);
    }

    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function routes(): iterable
    {
        yield 'Claude through Vertex AI' => ['vertex_ai/claude-new-alias', 'auto', true, false];
        yield 'known bare Claude' => ['claude-sonnet-4-6', 'auto', true, false];
        yield 'named OpenAI backend' => ['litellm_proxy/openai/gpt-6.2-sol', 'anthropic', false, true];
        yield 'named Gemini backend' => ['vertex_ai/gemini-4-hydrogen', 'anthropic', false, false];
        yield 'unknown gateway route default' => ['openrouter/team-model', 'auto', false, true];
        yield 'unknown gateway route opted in' => ['openrouter/team-model', 'anthropic', true, false];
        yield 'unknown bare route opted in' => ['team-model', 'anthropic', true, false];
        yield 'known Claude behind a gateway by default' => ['openrouter/anthropic/claude-sonnet-4-6', 'auto', false, true];
        yield 'known Claude behind a gateway opted in' => ['openrouter/anthropic/claude-sonnet-4-6', 'anthropic', true, false];
    }

    public function testManualCacheKeyAndPointSurviveDisabledAutomaticMessages(): void
    {
        $body = self::request('anthropic/claude-sonnet-4-6', [
            'cacheConfig' => new CacheConfig(ttl: '1h', messagesTtl: false),
            'params' => ['prompt_cache_key' => 'raw'],
        ], [
            Message::user([new TextBlock('question'), new CachePointBlock(ttl: '5m')]),
            Message::assistant('answer'),
            Message::user('follow-up'),
        ], new StreamOptions(sessionId: 'chat'));

        self::assertSame('raw', $body['prompt_cache_key']);
        self::assertSame(['type' => 'ephemeral'], $body['messages'][0]['content'][0]['cache_control']);
        self::assertSame('follow-up', $body['messages'][2]['content']);
    }

    public function testPreservesGeminiThoughtSignaturesAcrossInterleavedToolCallsAndReplay(): void
    {
        $history = [];
        $payloads = [
            ['choices' => [['delta' => ['content' => 'Looking up']]]],
            ['choices' => [['delta' => ['tool_calls' => [
                ['index' => 0, 'id' => 'first', 'function' => ['name' => 'lookup', 'arguments' => '{"q":']],
                ['index' => 1, 'id' => 'second__thought__encoded', 'function' => ['name' => 'locate', 'arguments' => '{"x":']],
            ]]]]],
            ['choices' => [['delta' => ['tool_calls' => [
                ['index' => 1, 'function' => ['arguments' => '2}']],
                ['index' => 0, 'function' => ['arguments' => '"value"}'], 'provider_specific_fields' => ['thought_signature' => 'field']],
            ]], 'finish_reason' => 'tool_calls']], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5]],
        ];
        $wire = implode('', array_map(static fn (array $chunk): string => 'data: ' . Json::encode($chunk) . "\n\n", $payloads));
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'text/event-stream'], $wire . "data: [DONE]\n\n"),
            new Response(200, [], '{"choices":[{"message":{"content":"done"}}]}'),
        ]));
        $stack->push(Middleware::history($history));
        $model = new LiteLLMModel('gemini/gemini-2.5-pro', client: new Client(['handler' => $stack]));
        $stream = $model->streamAggregated([Message::user('find it')]);
        iterator_to_array($stream);
        $first = $stream->getReturn();
        self::assertSame('Looking up', $first->message->text());
        self::assertSame(StopReason::ToolUse, $first->stopReason);
        self::assertSame(20, $first->metadata?->usage?->inputTokens);
        $calls = $first->message->toolUses();
        self::assertCount(2, $calls);
        self::assertSame(['q' => 'value'], $calls[0]->input);
        self::assertSame('first', $calls[0]->toolUseId);
        self::assertSame('field', $calls[0]->reasoningSignature);
        self::assertSame(['x' => 2], $calls[1]->input);
        self::assertSame('second__thought__encoded', $calls[1]->toolUseId);
        self::assertSame('encoded', $calls[1]->reasoningSignature);

        iterator_to_array($model->stream([Message::user('find it'), $first->message, Message::user([
            new ToolResultBlock($calls[0]->toolUseId, 'success', [new TextBlock('one')]),
            new ToolResultBlock($calls[1]->toolUseId, 'success', [new TextBlock('two')]),
        ])]));
        $messages = Json::decodeObject((string) $history[1]['request']->getBody())['messages'];
        $expected = ['first__thought__field', 'second__thought__encoded'];
        self::assertSame($expected, array_column($messages[1]['tool_calls'], 'id'));
        self::assertSame($expected, array_column(array_slice($messages, 2), 'tool_call_id'));
        self::assertSame('first', $first->message->toolUses()[0]->toolUseId);
    }

    public function testNonStreamingStructuredSignatureTakesPrecedenceOverEncodedId(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], Json::encode([
            'choices' => [['message' => ['tool_calls' => [[
                'id' => 'id__thought__encoded',
                'function' => ['name' => 'lookup', 'arguments' => '{}'],
                'provider_specific_fields' => ['thought_signature' => 'preferred'],
            ]]], 'finish_reason' => 'tool_calls']],
        ]))]))]);
        $model = new LiteLLMModel('gemini/gemini-2.5-pro', client: $client, additionalConfig: ['streaming' => false]);
        $stream = $model->streamAggregated([Message::user('find it')]);
        iterator_to_array($stream);
        $call = $stream->getReturn()->message->toolUses()[0];
        self::assertSame('id__thought__encoded', $call->toolUseId);
        self::assertSame('preferred', $call->reasoningSignature);
    }

    /**
     * @param array<string, mixed> $config
     * @param list<Message> $messages
     * @return array<string, mixed>
     */
    private static function request(string $model, array $config, array $messages, StreamOptions $options): array
    {
        $history = [];
        $response = new Response(200, [], '{"choices":[{"message":{"content":"ok"}}]}');
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::history($history));
        $provider = new LiteLLMModel($model, client: new Client(['handler' => $stack]), additionalConfig: $config);
        iterator_to_array($provider->stream($messages, $options));

        return Json::decodeObject((string) $history[0]['request']->getBody());
    }
}
