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
use Strands\Agent\Snapshot;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\ReasoningProviderData;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\GeminiModel;
use Strands\Models\Model;
use Strands\Models\OpenAIResponsesModel;
use Strands\Support\Json;

final class CurrentReasoningReplayTest extends TestCase
{
    public function testStatelessResponsesReplaysReasoningAndPrioritizesToolOutput(): void
    {
        $reasoning = $this->reasoningItem();
        $response = [
            'output' => [$reasoning, [
                'type' => 'function_call', 'call_id' => 'test-tool', 'name' => 'lookup', 'arguments' => '{}',
            ]],
            'status' => 'completed',
        ];
        $requests = [];
        $model = new OpenAIResponsesModel('key', 'gpt-6-sol', $this->client($requests, [
            new Response(200, [], Json::encode($response)),
            $this->finalResponse(),
        ]));
        $user = Message::user('Original request');
        $returned = $this->reply($model, [$user]);
        self::assertInstanceOf(ReasoningBlock::class, $returned->content[0]);
        self::assertSame('summary text', $returned->content[0]->text);
        self::assertSame('gpt-6-sol', $returned->content[0]->providerData?->modelId);
        $saved = new Snapshot([$returned], [], [], null, '');
        $restored = Snapshot::fromArray(Json::decodeObject(Json::encode($saved)))->messages[0];
        self::assertEquals($returned->content, $restored->content);

        $result = new ToolResultBlock('test-tool', 'success', [new TextBlock('Found')]);
        $this->reply($model, [$user, $restored, Message::user([new TextBlock('More context'), $result])]);

        self::assertSame(['reasoning.encrypted_content'], $requests[0]['include']);
        self::assertFalse($requests[0]['store']);
        self::assertSame($reasoning, $requests[1]['input'][1]);
        self::assertSame('function_call', $requests[1]['input'][2]['type']);
        self::assertSame('function_call_output', $requests[1]['input'][3]['type']);
        self::assertSame('More context', $requests[1]['input'][4]['content'][0]['text']);
    }

    public function testReasoningRejectionIsRetriedOnceAndScopedToModelId(): void
    {
        $this->expectErrorLog();
        $requests = [];
        $model = new OpenAIResponsesModel('key', 'gpt-6-sol', $this->client($requests, [
            new Response(400, [], Json::encode(['error' => ['message' => 'Encrypted reasoning was rejected']])),
            $this->finalResponse(),
            $this->finalResponse(),
            $this->finalResponse(),
        ]));
        $history = [$this->reasoningMessage('gpt-6-sol'), Message::user('Continue')];
        self::assertSame('Done', $this->reply($model, $history)->text());
        $this->reply($model, $history);
        $model->updateConfig(['modelId' => 'gpt-6-luna']);
        $this->reply($model, [$this->reasoningMessage('gpt-6-luna'), $history[1]]);

        self::assertSame('reasoning', $requests[0]['input'][0]['type']);
        self::assertSame('assistant', $requests[1]['input'][0]['role']);
        self::assertSame($requests[1]['input'], $requests[2]['input']);
        self::assertSame('reasoning', $requests[3]['input'][0]['type']);
    }

    public function testStatefulAndOtherModelsIgnoreHistoricalReasoningPayloads(): void
    {
        $this->expectErrorLog();
        $requests = [];
        foreach ([true, false] as $stateful) {
            $model = new OpenAIResponsesModel(
                'key',
                $stateful ? 'gpt-6-sol' : 'gpt-6-luna',
                $this->client($requests, [$this->finalResponse()]),
                ['stateful' => $stateful, 'params' => ['include' => null]],
            );
            $this->reply($model, [$this->reasoningMessage('gpt-6-sol'), Message::user('Continue')]);
        }

        self::assertCount(2, $requests);
        foreach ($requests as $request) {
            self::assertSame('assistant', $request['input'][0]['role']);
            self::assertSame('answer', $request['input'][0]['content']);
        }
        self::assertArrayNotHasKey('include', $requests[1]);
    }

    public function testStreamedReasoningIsNotRepeatedByTheTerminalResponse(): void
    {
        $requests = [];
        $item = $this->reasoningItem();
        $wire = $this->sse([
            ['type' => 'response.reasoning_summary_text.delta', 'delta' => 'summary ', 'item_id' => 'rs_1'],
            ['type' => 'response.reasoning_summary_text.delta', 'delta' => 'text', 'item_id' => 'rs_1'],
            ['type' => 'response.output_item.done', 'item' => $item],
            ['type' => 'response.output_text.delta', 'delta' => 'Done'],
            ['type' => 'response.completed', 'response' => ['output' => [$item], 'status' => 'completed']],
        ]);
        $model = new OpenAIResponsesModel('key', 'gpt-6-sol', $this->client($requests, [new Response(200, [], $wire)]));
        $message = $this->reply($model, [Message::user('Consider this')]);

        self::assertCount(2, $message->content);
        self::assertInstanceOf(ReasoningBlock::class, $message->content[0]);
        self::assertSame('summary text', $message->content[0]->text);
        self::assertSame('opaque', $message->content[0]->providerData?->data['encrypted_content']);
        self::assertSame('Done', $message->text());
    }

    public function testClaudeSignaturesStayWithinTheVendor(): void
    {
        $requests = [];
        $response = [
            'content' => [
                ['type' => 'thinking', 'thinking' => 'Thought', 'signature' => 'claude-sig'],
                ['type' => 'text', 'text' => 'Done'],
            ],
            'stop_reason' => 'end_turn',
        ];
        $claude = new AnthropicModel('key', 'claude-haiku-5-5', $this->client($requests, [
            new Response(200, [], Json::encode($response)),
        ]));
        $messages = [Message::user('Start'), $this->reply($claude, [Message::user('Start')]), Message::user('Finish')];
        self::assertInstanceOf(ReasoningBlock::class, $messages[1]->content[0]);
        self::assertSame('anthropic', $messages[1]->content[0]->providerData?->provider);

        $bedrockClaude = new BedrockModel('us.anthropic.claude-sonnet-5-5', apiKey: 'key');
        $claudePayload = $bedrockClaude->formatRequest($messages);
        self::assertSame('claude-sig', $claudePayload['messages'][1]['content'][0]['reasoningContent']['reasoningText']['signature']);
        $bedrockOther = new BedrockModel('amazon.nova-2-lite-v1:0', apiKey: 'key');
        $otherPayload = $bedrockOther->formatRequest($messages);
        self::assertStringNotContainsString('claude-sig', Json::encode($otherPayload));
    }

    public function testGeminiAnswerKeepsTextTogetherAndRetainsMultipleSignatures(): void
    {
        $requests = [];
        $wire = $this->sse([
            ['candidates' => [['content' => ['parts' => [['text' => 'First', 'thoughtSignature' => 'sig-1']]]]]],
            ['candidates' => [['content' => ['parts' => [['text' => ' second', 'thoughtSignature' => 'sig-2']]], 'finishReason' => 'STOP']]],
        ]);
        $model = new GeminiModel('key', 'gemini-3-flash-preview', $this->client($requests, [new Response(200, [], $wire)]));
        $reply = $this->reply($model, [Message::user('Answer')]);

        self::assertCount(3, $reply->content);
        self::assertSame('First second', $reply->text());
        self::assertInstanceOf(ReasoningBlock::class, $reply->content[1]);
        self::assertInstanceOf(ReasoningBlock::class, $reply->content[2]);
        self::assertSame('sig-1', $reply->content[1]->signature);
        self::assertSame('sig-2', $reply->content[2]->signature);
        self::assertSame('google', $reply->content[2]->providerData?->provider);
    }

    /** @return array{type: string, summary: list<array{type: string, text: string}>, id: string, encrypted_content: string} */
    private function reasoningItem(): array
    {
        return [
            'type' => 'reasoning',
            'summary' => [['type' => 'summary_text', 'text' => 'summary text']],
            'id' => 'rs_1',
            'encrypted_content' => 'opaque',
        ];
    }

    private function reasoningMessage(string $modelId): Message
    {
        $source = new ReasoningProviderData('openai_responses', $modelId, $this->reasoningItem());

        return Message::assistant([new ReasoningBlock(providerData: $source), new TextBlock('answer')]);
    }

    /** @param list<Message> $messages */
    private function reply(Model $model, array $messages): Message
    {
        $stream = $model->streamAggregated($messages);
        iterator_to_array($stream);

        return $stream->getReturn()->message;
    }

    private function finalResponse(): Response
    {
        return new Response(200, [], Json::encode([
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Done']]]],
            'status' => 'completed',
        ]));
    }

    /**
     * @param list<array<string, mixed>> $requests
     * @param list<Response> $responses
     */
    private function client(array &$requests, array $responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = Json::decodeObject((string) $request->getBody());

            return $request;
        }));

        return new Client(['handler' => $stack]);
    }

    /** @param list<array<string, mixed>> $frames */
    private function sse(array $frames): string
    {
        return implode('', array_map(static fn(array $frame): string => 'data: ' . Json::encode($frame) . "\n\n", $frames));
    }
}
