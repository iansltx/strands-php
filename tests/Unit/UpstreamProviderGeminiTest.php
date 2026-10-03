<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Messages\CachePointBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\GeminiModel;
use Strands\Support\Json;

final class UpstreamProviderGeminiTest extends TestCase
{
    public function testNonStreamingThoughtsAndSignatureOnlyPartsArePreserved(): void
    {
        $model = $this->model([['candidates' => [['content' => ['parts' => [
            ['text' => 'Thinking', 'thought' => true],
            ['thoughtSignature' => 'c2ln'],
            ['text' => 'Answer'],
            ['functionCall' => ['id' => 'call-native', 'name' => 'lookup', 'args' => ['q' => 'x']], 'thoughtSignature' => 'dG9vbA=='],
        ]]]], 'usageMetadata' => ['promptTokenCount' => 10, 'toolUsePromptTokenCount' => 3,
            'candidatesTokenCount' => 4, 'thoughtsTokenCount' => 5, 'cachedContentTokenCount' => 2]]]);
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream);
        $result = $stream->getReturn();
        self::assertSame('Answer', $result->message->text());
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[0]);
        self::assertSame('Thinking', $result->message->content[0]->text);
        self::assertSame('c2ln', $result->message->content[0]->signature);
        self::assertSame('call-native', $result->message->toolUses()[0]->toolUseId);
        self::assertSame('dG9vbA==', $result->message->toolUses()[0]->reasoningSignature);
        self::assertSame(13, $result->metadata?->usage?->inputTokens);
        self::assertSame(9, $result->metadata->usage->outputTokens);
        self::assertSame(2, $result->metadata->usage->cacheReadInputTokens);
    }

    public function testStreamingSignaturesSwitchBlocksAndUsageFallbackCountsToolPrompts(): void
    {
        $model = $this->model([
            ['candidates' => [['content' => ['parts' => [['text' => 'Visible']]]]]],
            ['candidates' => [['content' => ['parts' => [['thoughtSignature' => 'c2ln']]]]]],
            ['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'lookup', 'args' => []]]]]]]],
            ['candidates' => [['finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 10,
                'toolUsePromptTokenCount' => 2, 'totalTokenCount' => 18]],
        ], true);
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream);
        $result = $stream->getReturn();
        self::assertSame('Visible', $result->message->text());
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[1]);
        self::assertSame('c2ln', $result->message->content[1]->signature);
        self::assertStringStartsWith('gemini_tool_', $result->message->toolUses()[0]->toolUseId);
        self::assertSame(12, $result->metadata?->usage?->inputTokens);
        self::assertSame(6, $result->metadata->usage->outputTokens);
    }

    public function testHistoryReplaysThoughtsAndResolvesFunctionNamesFromCallIds(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"candidates":[]}')]));
        $stack->push(Middleware::history($history));
        $model = new GeminiModel('key', client: new Client(['handler' => $stack]));
        iterator_to_array($model->stream([
            Message::assistant([new ReasoningBlock('Thinking', 'c2ln'), new CachePointBlock(),
                new ToolUseBlock('lookup', 'call-1', ['q' => 'x'], 'dG9vbA==')]),
            Message::user(new ToolResultBlock('call-1', 'success', [new TextBlock('result')])),
        ]));
        $body = Json::decodeObject((string) $history[0]['request']->getBody());
        self::assertSame(['text' => 'Thinking', 'thought' => true, 'thoughtSignature' => 'c2ln'], $body['contents'][0]['parts'][0]);
        self::assertSame('call-1', $body['contents'][0]['parts'][1]['functionCall']['id']);
        self::assertSame('dG9vbA==', $body['contents'][0]['parts'][1]['thoughtSignature']);
        self::assertSame('lookup', $body['contents'][1]['parts'][0]['functionResponse']['name']);
        self::assertSame('call-1', $body['contents'][1]['parts'][0]['functionResponse']['id']);
    }

    /** @param list<array<string, mixed>> $payloads */
    private function model(array $payloads, bool $sse = false): GeminiModel
    {
        $body = $sse
            ? implode('', array_map(static fn(array $payload): string => 'data: ' . Json::encode($payload) . "\n\n", $payloads))
            : Json::encode($payloads[0]);

        return new GeminiModel('key', client: new Client(['handler' => HandlerStack::create(
            new MockHandler([new Response(200, [], $body)]),
        )]));
    }
}
