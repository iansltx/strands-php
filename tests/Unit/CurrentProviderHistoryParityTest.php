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
use Strands\Messages\CachePointBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\GeminiModel;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\StreamOptions;
use Strands\Support\Json;

final class CurrentProviderHistoryParityTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function locationSkippingProviders(): iterable
    {
        yield 'Claude' => ['Anthropic', ['content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn']];
        yield 'Gemini' => ['Gemini', ['candidates' => [['content' => ['parts' => [['text' => 'ok']]], 'finishReason' => 'STOP']]]];
        yield 'Chat Completions' => ['OpenAI Chat Completions', ['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]];
        yield 'Responses' => ['OpenAI Responses', ['status' => 'completed', 'output' => []]];
    }

    /** @param array<string, mixed> $response */
    #[DataProvider('locationSkippingProviders')]
    public function testMediaLocationNoticesAreAggregatedAcrossTheRequest(string $provider, array $response): void
    {
        $this->expectErrorLog();
        $history = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], Json::encode($response))]));
        $handler->push(Middleware::history($history));
        $client = new Client(['handler' => $handler]);
        $model = match ($provider) {
            'Anthropic' => new AnthropicModel(apiKey: 'test-key', client: $client),
            'Gemini' => new GeminiModel(apiKey: 'test-key', client: $client),
            'OpenAI Chat Completions' => new OpenAIModel(client: $client),
            'OpenAI Responses' => new OpenAIResponsesModel(client: $client),
            default => throw new \InvalidArgumentException('Unknown provider fixture.'),
        };
        $location = new ImageBlock('png', ['location' => ['uri' => 's3://test-fixtures/sample.png']]);

        iterator_to_array($model->stream([
            Message::user([$location, new TextBlock('starting request')]),
            Message::assistant('prior reply'),
            Message::user([new TextBlock('latest request'), $location]),
        ]), false);

        $body = (string) $history[0]['request']->getBody();
        self::assertStringContainsString('starting request', $body);
        self::assertStringContainsString('latest request', $body);
        self::assertStringNotContainsString('s3://test-fixtures', $body);
        $logPath = ini_get('error_log');
        self::assertIsString($logPath);
        $log = (string) file_get_contents($logPath);
        self::assertSame(1, substr_count($log, 'media location sources'));
        self::assertStringContainsString("count=<2> | {$provider} skipped media location sources.", $log);
        self::assertStringNotContainsString('s3://test-fixtures', $log);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function bedrockReasoningModels(): iterable
    {
        foreach (
            [
            'openai.gpt-oss-120b-1:0',
            'moonshot.kimi-k2-thinking',
            'minimax.minimax-m2.5',
            'amazon.nova-2-lite-v1:0',
            'nvidia.nemotron-nano-12b-v2',
            'qwen.qwen3-32b-v1:0',
            'unknown.vendor-model',
            ] as $modelId
        ) {
            yield $modelId => [$modelId, ['unsigned', 'redacted']];
        }
        foreach (
            [
            'global.anthropic.claude-opus-5',
            'US.ANTHROPIC.CLAUDE-SONNET-5-5',
            'claude-haiku-5-5',
            'arn:aws:bedrock:us-west-2::foundation-model/anthropic.claude-sonnet-4-5',
            ] as $modelId
        ) {
            yield $modelId => [$modelId, ['signed', 'redacted']];
        }
        foreach (
            [
            'us.amazon.nova-lite-v1:0',
            'us.amazon.nova-pro-v1:0',
            'google.gemma-3-27b-it',
            'us.meta.llama3-3-70b-instruct-v1:0',
            'mistral.devstral-2-123b',
            'mistral.ministral-3-14b-instruct',
            'mistral.mistral-large-3-675b-instruct',
            'nvidia.nemotron-nano-9b-v2',
            'nvidia.nemotron-super-3-120b',
            'openai.gpt-5.5',
            'openai.gpt-6.1-sol',
            'qwen.qwen3-235b-a22b-2507-v1:0',
            'qwen.qwen3-coder-480b-a35b-v1:0',
            'writer.palmyra-x5-v1:0',
            'xai.grok-4.1-fast',
            ] as $modelId
        ) {
            yield $modelId => [$modelId, ['redacted']];
        }
        foreach (
            [
            'us.deepseek.r1-v1:0',
            'DEEPSEEK',
            'arn:aws:bedrock:us-west-2::foundation-model/deepseek.r1-v1:0',
            ] as $modelId
        ) {
            yield $modelId => [$modelId, []];
        }
        foreach (
            [
            'arn:aws:bedrock:us-west-2:123456789012:application-inference-profile/abc123',
            'arn:aws:bedrock:us-west-2::foundation-model/openai.gpt-6-sol',
            'abc123xyz',
            ] as $modelId
        ) {
            yield $modelId => [$modelId, ['signed', 'unsigned', 'redacted']];
        }
    }

    /** @param list<string> $kept */
    #[DataProvider('bedrockReasoningModels')]
    public function testBedrockReplaysOnlyReasoningAcceptedByTheTarget(string $modelId, array $kept): void
    {
        $blocks = [
            'signed' => new ReasoningBlock('Claude thinking', 'sig'),
            'unsigned' => new ReasoningBlock('gpt-oss thinking'),
            'redacted' => new ReasoningBlock(redactedContent: 'opaque'),
        ];
        $model = $this->bedrock($modelId);
        foreach ([Message::assistant(...), Message::user(...)] as $message) {
            $request = $model->formatRequest([
                Message::user('Hello'),
                $message([...array_values($blocks), new TextBlock('Response')]),
            ]);
            $expected = array_map(static fn(string $name): array => $blocks[$name]->toArray(), $kept);
            $expected[] = ['text' => 'Response'];
            self::assertSame($expected, $request['messages'][1]['content']);
        }
    }

    public function testBedrockDistinguishesEmptySignaturesFromTheNonemptyStringZero(): void
    {
        $messages = [Message::assistant([
            new ReasoningBlock('unsigned', ''),
            new ReasoningBlock('signed', '0'),
            new ReasoningBlock(signature: 'sig-only'),
        ])];
        self::assertSame([
            ['reasoningContent' => ['reasoningText' => ['text' => 'signed', 'signature' => '0']]],
            ['reasoningContent' => ['reasoningText' => ['signature' => 'sig-only']]],
        ], $this->bedrock('anthropic.claude-sonnet-5-5')->formatRequest($messages)['messages'][0]['content']);
        self::assertSame([
            ['reasoningContent' => ['reasoningText' => ['text' => 'unsigned']]],
        ], $this->bedrock('openai.gpt-oss-120b-1:0')->formatRequest($messages)['messages'][0]['content']);
    }

    public function testBedrockOmitsMessagesWhoseReasoningIsEntirelyRejectedOnTheWire(): void
    {
        $requests = [];
        $client = $this->mockClient($requests, Json::encode([
            'output' => ['message' => ['role' => 'assistant', 'content' => []]],
            'stopReason' => 'end_turn',
        ]));
        $model = new BedrockModel(
            'us.deepseek.r1-v1:0',
            region: 'us-east-1',
            client: $client,
            additionalConfig: ['streaming' => false],
            apiKey: 'bedrock-test-key',
        );
        iterator_to_array($model->stream([
            Message::user('Hello'),
            Message::assistant([new ReasoningBlock('thinking', 'sig'), new ReasoningBlock(redactedContent: 'opaque')]),
            Message::user('Follow up'),
        ]));
        self::assertCount(1, $requests);
        self::assertSame([
            ['role' => 'user', 'content' => [['text' => 'Hello']]],
            ['role' => 'user', 'content' => [['text' => 'Follow up']]],
        ], Json::decodeObject((string) $requests[0]->getBody())['messages']);
    }

    public function testAnthropicDropsUnsignedAndEmptyReasoningAndOmitsEmptyMessages(): void
    {
        $this->expectErrorLog();
        $requests = [];
        $model = new AnthropicModel('test-key', client: $this->mockClient($requests));
        iterator_to_array($model->stream([
            Message::user('Hello'),
            Message::assistant([
                new ReasoningBlock('unsigned'),
                new ReasoningBlock('empty signature', ''),
                new ReasoningBlock(),
                new ReasoningBlock(redactedContent: ''),
            ]),
            Message::assistant([new ReasoningBlock('unsigned'), new TextBlock('Answer')]),
            Message::assistant([
                new ReasoningBlock('Thinking', 'sig'),
                new ReasoningBlock(signature: 'sig-only'),
                new ReasoningBlock('Zero is a signature', '0'),
                new ReasoningBlock(redactedContent: 'opaque'),
            ]),
        ]));
        self::assertCount(1, $requests);
        self::assertSame([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hello']]],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Answer']]],
            ['role' => 'assistant', 'content' => [
                ['type' => 'thinking', 'thinking' => 'Thinking', 'signature' => 'sig'],
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-only'],
                ['type' => 'thinking', 'thinking' => 'Zero is a signature', 'signature' => '0'],
                ['type' => 'redacted_thinking', 'data' => 'opaque'],
            ]],
        ], Json::decodeObject((string) $requests[0]->getBody())['messages']);
    }

    public function testAnthropicFiltersToolResultContentWithoutLeavingNullBlocks(): void
    {
        $requests = [];
        $model = new AnthropicModel('test-key', client: $this->mockClient($requests));
        iterator_to_array($model->stream([Message::user([
            new ToolResultBlock('call-1', 'success', [new ReasoningBlock('unsigned'), new TextBlock('Result')]),
            new ToolResultBlock('call-2', 'success', [new ReasoningBlock('unsigned')]),
        ])]));
        $content = Json::decodeObject((string) $requests[0]->getBody())['messages'][0]['content'];
        self::assertSame('Result', $content[0]['content']);
        self::assertSame([], $content[1]['content']);
    }

    public function testAnthropicCacheMarkersOnlyAttachToSurvivingBlocks(): void
    {
        $this->expectErrorLog();
        $requests = [];
        $model = new AnthropicModel('test-key', client: $this->mockClient($requests));
        iterator_to_array($model->stream([
            Message::user([new TextBlock('Question'), new ReasoningBlock('unsigned'), new CachePointBlock()]),
            Message::assistant([new ReasoningBlock('unsigned'), new CachePointBlock()]),
        ], new StreamOptions(systemPrompt: [
            new TextBlock('System'), new ReasoningBlock('unsigned'), new CachePointBlock(),
        ])));
        $body = Json::decodeObject((string) $requests[0]->getBody());
        self::assertSame([
            ['role' => 'user', 'content' => [[
                'type' => 'text', 'text' => 'Question', 'cache_control' => ['type' => 'ephemeral'],
            ]]],
        ], $body['messages']);
        self::assertSame([[
            'type' => 'text', 'text' => 'System', 'cache_control' => ['type' => 'ephemeral'],
        ]], $body['system']);
    }

    /** @return iterable<string, array{string}> */
    public static function blankGuardTexts(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'newline' => ["\n"];
        yield 'mixed whitespace' => [" \t\n "];
        yield 'unicode whitespace' => ["\u{00a0}\u{2003}"];
    }

    #[DataProvider('blankGuardTexts')]
    public function testBedrockDoesNotWrapBlankGuardTextButStillWrapsItsSiblingImage(string $text): void
    {
        $request = $this->bedrock('anthropic.claude-sonnet-5-5', ['guardrailLatestMessage' => true])->formatRequest([
            Message::user([new TextBlock($text), new ImageBlock('png', ['bytes' => 'image'])]),
            Message::user(new ToolResultBlock('call-1', 'success', [new TextBlock('Result')])),
        ]);
        self::assertSame([
            ['text' => $text],
            ['guardContent' => ['image' => ['format' => 'png', 'source' => ['bytes' => base64_encode('image')]]]],
        ], $request['messages'][0]['content']);
        self::assertArrayHasKey('toolResult', $request['messages'][1]['content'][0]);
    }

    public function testBedrockPreservesPaddingWhenWrappingNonblankGuardText(): void
    {
        $request = $this->bedrock('anthropic.claude-sonnet-5-5', ['guardrailLatestMessage' => true])
            ->formatRequest([Message::user('  hello  ')]);
        self::assertSame([
            ['guardContent' => ['text' => ['text' => '  hello  ']]],
        ], $request['messages'][0]['content']);
    }

    /** @param array<string, mixed> $config */
    private function bedrock(string $modelId, array $config = []): BedrockModel
    {
        return new BedrockModel(
            $modelId,
            region: 'us-east-1',
            client: new Client(['handler' => new MockHandler()]),
            additionalConfig: $config,
            apiKey: 'bedrock-test-key',
        );
    }

    /** @param list<RequestInterface> $requests */
    private function mockClient(array &$requests, string $body = '{"content":[],"stop_reason":"end_turn"}'): Client
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $body)]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        return new Client(['handler' => $stack]);
    }
}
