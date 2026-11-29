<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Exceptions\ModelException;
use Strands\Messages\CachePointBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Models\CacheConfig;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\StreamOptions;
use Strands\Models\VercelModel;
use Strands\Support\Json;
use Strands\Tests\Fixtures\RecordingVercelProvider;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolSpec;

final class CurrentVercelModelTest extends TestCase
{
    public function testFormatsHistoryMediaAndToolsWithProviderCallSettings(): void
    {
        $provider = new RecordingVercelProvider();
        $model = new VercelModel($provider, ['maxTokens' => 10, 'maxOutputTokens' => 20, 'temperature' => 0.25]);
        $messages = [
            Message::user('first'),
            Message::assistant([new ReasoningBlock('thoughts'), new ToolUseBlock('lookup', 'call-1'), new ToolUseBlock('lookup', 'call-2')]),
            Message::user([
                new TextBlock('follow-up'),
                new ToolResultBlock('call-1', 'success', [new JsonBlock(['count' => 2]), new ImageBlock('png', ['bytes' => "\x89"])]),
                new ToolResultBlock('call-2', 'error', [new TextBlock('could not'), new TextBlock('find')]),
                new ImageBlock('png', ['url' => 'https://example.test/image.png']),
                new DocumentBlock('notes', 'txt', ['content' => [['text' => 'one'], ['text' => 'two']]]),
                new VideoBlock('mp4', ['bytes' => "\x00\xff"]),
            ]),
        ];
        iterator_to_array($model->stream($messages, new StreamOptions(
            systemPrompt: [new TextBlock('be '), new CachePointBlock(), new TextBlock('precise')],
            toolSpecs: [new ToolSpec('lookup', 'Look up a value')],
            toolChoice: ToolChoice::tool('lookup'),
        )), false);
        $call = $provider->calls[0];
        self::assertSame(20, $call['maxOutputTokens']);
        self::assertSame(0.25, $call['temperature']);
        self::assertArrayNotHasKey('maxTokens', $call);
        self::assertSame(['type' => 'tool', 'toolName' => 'lookup'], $call['toolChoice']);
        self::assertSame('[{"type":"function","name":"lookup","description":"Look up a value","inputSchema":{"type":"object","properties":{}}}]', Json::encode($call['tools']));
        self::assertSame([
            ['role' => 'system', 'content' => 'be precise'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'first']]],
            ['role' => 'assistant', 'content' => [
                ['type' => 'reasoning', 'text' => 'thoughts'],
                ['type' => 'tool-call', 'toolCallId' => 'call-1', 'toolName' => 'lookup', 'input' => []],
                ['type' => 'tool-call', 'toolCallId' => 'call-2', 'toolName' => 'lookup', 'input' => []],
            ]],
            ['role' => 'tool', 'content' => [[
                'type' => 'tool-result', 'toolCallId' => 'call-1', 'toolName' => 'lookup', 'output' => ['type' => 'content', 'value' => [
                    ['type' => 'text', 'text' => '{"count":2}'],
                    ['type' => 'file-data', 'data' => 'iQ==', 'mediaType' => 'image/png'],
                ]],
            ]]],
            ['role' => 'tool', 'content' => [[
                'type' => 'tool-result', 'toolCallId' => 'call-2', 'toolName' => 'lookup', 'output' => ['type' => 'error-text', 'value' => "could not\nfind"],
            ]]],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'follow-up'],
                ['type' => 'file', 'data' => ['url' => 'https://example.test/image.png'], 'mediaType' => 'image/png'],
                ['type' => 'text', 'text' => 'one'], ['type' => 'text', 'text' => 'two'],
                ['type' => 'file', 'data' => 'AP8=', 'mediaType' => 'video/mp4'],
            ]],
        ], Json::decodeObject(Json::encode($call['prompt'])));
        self::assertSame('wrapped', $model->modelId());
        $model->updateConfig(['modelId' => 'gpt-6.2']);
        self::assertSame('gpt-6.2', $model->modelId());
        self::assertFalse($model->modelInfo()->capabilities->serverSideSummary);
    }

    public function testInterleavedToolInputsRunOnceAndKeepAggregatedUsage(): void
    {
        $provider = new RecordingVercelProvider(responses: [[
            ['type' => 'stream-start'],
            ['type' => 'reasoning-start', 'id' => 'r'],
            ['type' => 'reasoning-delta', 'id' => 'r', 'delta' => 'Thinking'],
            ['type' => 'reasoning-end', 'id' => 'r'],
            ['type' => 'tool-input-start', 'id' => 'first', 'toolName' => 'lookup'],
            ['type' => 'tool-input-delta', 'id' => 'first', 'delta' => '{"key":'],
            ['type' => 'tool-input-start', 'id' => 'second', 'toolName' => 'lookup'],
            ['type' => 'tool-input-delta', 'id' => 'second', 'delta' => '{"key":2}'],
            ['type' => 'tool-input-end', 'id' => 'second'],
            ['type' => 'tool-input-delta', 'id' => 'first', 'delta' => '1}'],
            ['type' => 'tool-input-end', 'id' => 'first'],
            ['type' => 'tool-call', 'toolCallId' => 'first', 'toolName' => 'lookup', 'input' => '{}'],
            ['type' => 'tool-call', 'toolCallId' => 'native', 'toolName' => 'lookup', 'input' => ['key' => 3], 'providerExecuted' => true],
            self::finish('stop'),
        ], [
            ['type' => 'stream-start'],
            ['type' => 'text-start', 'id' => 't'],
            ['type' => 'text-delta', 'id' => 't', 'delta' => 'Done'],
            ['type' => 'text-end', 'id' => 't'],
            self::finish('stop'),
        ]]);
        $model = new VercelModel($provider);
        $seen = [];
        $schema = ['type' => 'object', 'properties' => ['key' => ['type' => 'integer']], 'required' => ['key']];
        $tool = new FunctionTool('lookup', 'Find a value', $schema, static function (array $input) use (&$seen): string {
            $seen[] = $input['key'];

            return 'Found';
        });
        $agent = new Agent(new AgentConfig(model: $model, tools: [$tool]));
        $result = $agent->invoke('Please find two values');
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('Done', $result->text());
        self::assertCount(2, $provider->calls);
        sort($seen);
        self::assertSame([1, 2], $seen);
        self::assertSame(7, $result->message->metadata['usage']['inputTokens'] ?? null);
        self::assertSame(5, $result->message->metadata['usage']['cacheReadInputTokens'] ?? null);
        self::assertSame(1, $result->message->metadata['usage']['cacheWriteInputTokens'] ?? null);
        self::assertSame(9, $result->message->metadata['usage']['totalTokens'] ?? null);
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string, StopReason}> */
    public static function stopCases(): iterable
    {
        $tool = ['type' => 'tool-call', 'toolCallId' => 'call', 'toolName' => 'lookup', 'input' => '{}'];
        yield 'complete' => [[$tool], 'stop', StopReason::ToolUse];
        yield 'provider executed' => [[$tool + ['providerExecuted' => true]], 'stop', StopReason::EndTurn];
        yield 'incomplete' => [[['type' => 'tool-input-start', 'id' => 'call', 'toolName' => 'lookup']], 'stop', StopReason::EndTurn];
        yield 'length' => [[$tool], 'length', StopReason::MaxTokens];
        yield 'filtered' => [[$tool], 'content-filter', StopReason::ContentFiltered];
    }

    /** @param list<array<string, mixed>> $parts */
    #[DataProvider('stopCases')]
    public function testFinishReasonRespectsOnlyCompleteClientTools(array $parts, string $finish, StopReason $expected): void
    {
        $provider = new RecordingVercelProvider(responses: [[['type' => 'stream-start'], ...$parts, self::finish($finish)]]);
        $events = iterator_to_array((new VercelModel($provider))->stream([]), false);
        $stop = end($events);
        self::assertInstanceOf(ModelMessageStopEvent::class, $stop);
        self::assertSame($expected, $stop->stopReason);
    }

    public function testInFlightTextAndToolDeltasReachTheCallerBeforeTheProviderCompletes(): void
    {
        $provider = new RecordingVercelProvider();
        $provider->onStream = static function (): iterable {
            yield ['type' => 'stream-start'];
            yield ['type' => 'text-start', 'id' => 't'];
            yield ['type' => 'text-delta', 'id' => 't', 'delta' => 'Partial'];
            yield ['type' => 'text-end', 'id' => 't'];
            yield ['type' => 'tool-input-start', 'id' => 'u', 'toolName' => 'lookup'];
            yield ['type' => 'tool-input-delta', 'id' => 'u', 'delta' => '{"key":'];
            throw new ModelException('Terminated');
        };
        $deltas = [];
        try {
            foreach ((new VercelModel($provider))->stream([]) as $event) {
                if ($event instanceof ModelContentBlockDeltaEvent) {
                    $deltas[] = $event->delta;
                }
            }
            self::fail('The provider error must propagate');
        } catch (ModelException $exception) {
            self::assertSame('Terminated', $exception->getMessage());
        }
        self::assertSame([
            ['type' => 'textDelta', 'text' => 'Partial'],
            ['type' => 'toolUseInputDelta', 'input' => '{"key":'],
        ], $deltas);
    }

    public function testAnthropicAndBedrockRouteCheckpointsToDurableParts(): void
    {
        $cache = new CacheConfig(ttl: '1h', toolsTtl: '5m', systemPromptTtl: false);
        $messages = [
            Message::user('durable'),
            Message::assistant(new ToolUseBlock('lookup', 'call')),
            Message::user([new ToolResultBlock('call', 'success', [new TextBlock('value')]), new TextBlock('per call')]),
        ];
        $options = new StreamOptions('system', [new ToolSpec('lookup', 'Tool')], dynamicTrailingBlocks: 1);
        $anthropic = new RecordingVercelProvider('anthropic.messages');
        iterator_to_array((new VercelModel($anthropic, ['cacheConfig' => $cache]))->stream($messages, $options), false);
        self::assertSame(['type' => 'ephemeral', 'ttl' => '5m'], $anthropic->calls[0]['tools'][0]['providerOptions']['anthropic']['cacheControl']);
        self::assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $anthropic->calls[0]['prompt'][3]['content'][0]['providerOptions']['anthropic']['cacheControl']);
        self::assertArrayNotHasKey('providerOptions', $anthropic->calls[0]['prompt'][0]);
        self::assertArrayNotHasKey('providerOptions', $anthropic->calls[0]['prompt'][4]['content'][0]);

        $bedrock = new RecordingVercelProvider('amazon-bedrock.chat');
        $nova = new VercelModel($bedrock, ['modelId' => 'us.amazon.nova-lite-v1:0', 'cacheConfig' => new CacheConfig(ttl: '1h')]);
        iterator_to_array($nova->stream($messages, $options), false);
        self::assertSame('bedrock', $nova->providerName());
        self::assertSame('cachePoints', $nova->modelInfo()->capabilities->promptCaching);
        self::assertSame(['type' => 'default'], $bedrock->calls[0]['prompt'][0]['providerOptions']['bedrock']['cachePoint']);
        self::assertSame(['type' => 'default'], $bedrock->calls[0]['prompt'][1]['content'][0]['providerOptions']['bedrock']['cachePoint']);
        self::assertArrayNotHasKey('providerOptions', $bedrock->calls[0]['prompt'][3]['content'][0]);
        self::assertArrayNotHasKey('providerOptions', $bedrock->calls[0]['tools'][0]);

        $nova->updateConfig(['modelId' => 'anthropic.claude-future-9']);
        iterator_to_array($nova->stream($messages, $options), false);
        self::assertSame(['type' => 'default', 'ttl' => '1h'], $bedrock->calls[1]['prompt'][3]['content'][0]['providerOptions']['bedrock']['cachePoint']);
        $nova->updateConfig(['modelId' => 'openai.gpt-6.2']);
        iterator_to_array($nova->stream($messages, $options), false);
        self::assertSame('auto', $nova->modelInfo()->capabilities->promptCaching);
        self::assertArrayNotHasKey('providerOptions', $bedrock->calls[2]['prompt'][0]);
    }

    public function testOpenAIRetentionPreservesExplicitProviderOptionsAndCapabilityOverride(): void
    {
        $provider = new RecordingVercelProvider('openai.responses');
        $options = ['other' => ['keep' => true], 'openai' => ['promptCacheKey' => 'explicit']];
        $model = new VercelModel($provider, [
            'providerOptions' => $options,
            'cacheConfig' => new CacheConfig(ttl: '24h', cacheKey: 'auto-key'),
        ]);
        iterator_to_array($model->stream([Message::user('request')]), false);
        self::assertSame(['other' => ['keep' => true], 'openai' => ['promptCacheKey' => 'explicit', 'promptCacheRetention' => '24h']], $provider->calls[0]['providerOptions']);
        $model->updateConfig(['modelInfo' => ['capabilities' => ['promptCaching' => 'unsupported']]]);
        iterator_to_array($model->stream([Message::user('request')]), false);
        self::assertSame($options, $provider->calls[1]['providerOptions']);
    }

    /** @return array<string, mixed> */
    private static function finish(string $unified): array
    {
        return [
            'type' => 'finish',
            'finishReason' => ['unified' => $unified, 'raw' => $unified],
            'usage' => ['inputTokens' => ['total' => 7, 'cacheRead' => 5, 'cacheWrite' => 1], 'outputTokens' => ['total' => 2]],
        ];
    }
}
