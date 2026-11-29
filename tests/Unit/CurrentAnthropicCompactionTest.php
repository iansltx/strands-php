<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Messages\Message;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockInvokeModelConfig;
use Strands\Models\SummarizeOptions;
use Strands\Support\Json;

final class CurrentAnthropicCompactionTest extends TestCase
{
    public function testNativeCompactionUsesSignedCheckpointsAndReplaysFromTheLastOne(): void
    {
        $events = [
            ['type' => 'message_start', 'message' => ['content' => [], 'usage' => ['input_tokens' => 0, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => [
                'type' => 'compaction', 'content' => null, 'signature' => 'checkpoint-signature',
            ]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'compaction_delta', 'content' => 'A signed handoff.']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'compaction'], 'usage' => [
                'iterations' => [
                    ['type' => 'compaction', 'input_tokens' => 10, 'output_tokens' => 3, 'cache_read_input_tokens' => 5],
                    ['type' => 'compaction', 'input_tokens' => 1, 'output_tokens' => 2, 'cache_read_input_tokens' => 1],
                ],
            ]],
            ['type' => 'message_stop'],
        ];
        $stream = implode('', array_map(static fn (array $event): string => 'data: ' . Json::encode($event) . "\n\n", $events));
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'text/event-stream'], $stream),
            self::textResponse('continues'),
        ]));
        $stack->push(Middleware::history($history));
        $model = new AnthropicModel('test', 'claude-opus-5-5', new Client(['handler' => $stack]), [
            'betas' => ['other-beta'],
            'stopSequences' => ['STOP'],
            'params' => ['context_management' => ['edits' => []]],
        ]);
        $original = [Message::user('Original conversation.')];
        $result = $model->summarize($original, new SummarizeOptions(systemPrompt: 'System rules.', instructions: 'Keep account IDs.'));
        self::assertEquals(new SummaryBlock('A signed handoff.', 'anthropic', 'checkpoint-signature'), $result->content[0]);
        self::assertSame([
            'inputTokens' => 11, 'outputTokens' => 5, 'totalTokens' => 22, 'cacheReadInputTokens' => 6,
        ], $result->usage?->toArray());

        iterator_to_array($model->stream([
            Message::user('Old conversation.'),
            Message::assistant(new SummaryBlock('Obsolete summary.', 'anthropic', 'old-signature')),
            Message::assistant([new TextBlock('Old prefix.'), $result->content[0], new TextBlock('Keep this tail.')]),
            Message::user('And this turn.'),
        ]));
        self::assertIsArray($history);
        self::assertCount(2, $history);
        self::assertSame('other-beta,compact-2026-09-04', $history[0]['request']->getHeaderLine('anthropic-beta'));
        self::assertSame('other-beta,compact-2026-09-04', $history[1]['request']->getHeaderLine('anthropic-beta'));
        $native = Json::decodeObject((string) $history[0]['request']->getBody());
        self::assertSame(['type' => 'summarize', 'instructions' => 'Keep account IDs.'], $native['compaction']);
        self::assertSame('System rules.', $native['system']);
        self::assertArrayNotHasKey('stop_sequences', $native);
        self::assertArrayNotHasKey('context_management', $native);
        self::assertSame([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Original conversation.']]]], $native['messages']);
        $replay = Json::decodeObject((string) $history[1]['request']->getBody());
        self::assertSame([[
            'role' => 'assistant', 'content' => [
                ['type' => 'compaction', 'content' => 'A signed handoff.', 'signature' => 'checkpoint-signature'],
                ['type' => 'text', 'text' => 'Keep this tail.'],
            ],
        ], [
            'role' => 'user', 'content' => [['type' => 'text', 'text' => 'And this turn.']],
        ]], $replay['messages']);
        self::assertArrayNotHasKey('compaction', $replay);
    }

    public function testMissingNativeSummaryFallsBackAndCountsBothCalls(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([self::textResponse('not a checkpoint'), self::textResponse('plain summary')]));
        $stack->push(Middleware::history($history));
        $model = new AnthropicModel('test', 'claude-opus-5-5', new Client(['handler' => $stack]));

        $result = $model->summarize([Message::user('message')]);

        self::assertEquals(new SummaryBlock('plain summary'), $result->content[0]);
        self::assertSame(14, $result->usage?->totalTokens());
        self::assertIsArray($history);
        self::assertCount(2, $history);
        self::assertSame('compact-2026-09-04', $history[0]['request']->getHeaderLine('anthropic-beta'));
        self::assertFalse($history[1]['request']->hasHeader('anthropic-beta'));
        self::assertStringContainsString('handoff', (string) $history[1]['request']->getBody());
    }

    public function testBedrockInvokeModelCarriesTheCompactionBetaInTheSignedRequestBody(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], Json::encode([
            'content' => [['type' => 'compaction', 'content' => 'cloud summary', 'signature' => 'cloud-signed']],
            'stop_reason' => 'compaction',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 2],
        ]))]));
        $stack->push(Middleware::history($history));
        $model = new AnthropicModel(
            modelId: 'global.anthropic.claude-opus-5-5',
            client: new Client(['handler' => $stack]),
            bedrock: new BedrockInvokeModelConfig(region: 'us-east-1', accessKeyId: 'test', secretAccessKey: 'test-secret'),
        );
        $result = $model->summarize([Message::user('cloud request')]);

        self::assertEquals(new SummaryBlock('cloud summary', 'anthropic', 'cloud-signed'), $result->content[0]);
        self::assertIsArray($history);
        $request = $history[0]['request'];
        self::assertStringContainsString('global.anthropic.claude-opus-5-5', $request->getUri()->getPath());
        self::assertStringStartsWith('AWS4-HMAC-SHA256', $request->getHeaderLine('Authorization'));
        $body = Json::decodeObject((string) $request->getBody());
        self::assertSame(['compact-2026-09-04'], $body['anthropic_beta']);
        self::assertSame(['type' => 'summarize'], $body['compaction']);
    }

    private static function textResponse(string $text): Response
    {
        return new Response(200, [], Json::encode([
            'role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 5, 'output_tokens' => 2],
        ]));
    }
}
