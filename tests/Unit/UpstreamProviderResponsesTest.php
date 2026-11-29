<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Exceptions\MaxTokensException;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\CachePointBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\OpenAIResponsesModel;
use Strands\Support\Json;

final class UpstreamProviderResponsesTest extends TestCase
{
    public function testHistoryUsesValidAssistantAndTopLevelToolItems(): void
    {
        $this->expectErrorLog();
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"output":[]}')]));
        $stack->push(Middleware::history($history));
        $model = new OpenAIResponsesModel('key', client: new Client(['handler' => $stack]));
        iterator_to_array($model->stream([
            Message::assistant([new TextBlock('First'), new ReasoningBlock('secret'), new CachePointBlock(),
                new ToolUseBlock('lookup', 'call-1', ['q' => '日本語'])]),
            Message::user([new TextBlock('Next'), new ToolResultBlock('call-1', 'success', [new JsonBlock(['ok' => true])])]),
        ]));
        $body = Json::decodeObject((string) $history[0]['request']->getBody());
        self::assertSame(['role' => 'assistant', 'content' => 'First'], $body['input'][0]);
        self::assertSame(['type' => 'function_call', 'call_id' => 'call-1', 'name' => 'lookup',
            'arguments' => Json::encode(['q' => '日本語'])], $body['input'][1]);
        self::assertSame(['type' => 'function_call_output', 'call_id' => 'call-1', 'output' => '{"ok":true}'], $body['input'][2]);
        self::assertSame('Next', $body['input'][3]['content'][0]['text']);
    }

    public function testDocumentsAndImagesUseNativePartsAndSkipLocations(): void
    {
        $this->expectErrorLog();
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"output":[]}')]));
        $stack->push(Middleware::history($history));
        $model = new OpenAIResponsesModel('key', client: new Client(['handler' => $stack]));
        iterator_to_array($model->stream([
            Message::user([new DocumentBlock('report', 'pdf', ['bytes' => 'pdf']),
                new ImageBlock('png', ['bytes' => 'png']),
                new DocumentBlock('remote', 'pdf', ['location' => ['uri' => 's3://bucket/report']])]),
            Message::user(new ToolResultBlock('call-1', 'success', [new TextBlock('Result'),
                new DocumentBlock('report.pdf', 'pdf', ['bytes' => 'pdf'])])),
        ]));
        $body = Json::decodeObject((string) $history[0]['request']->getBody());
        self::assertCount(2, $body['input'][0]['content']);
        self::assertSame(['type' => 'input_file', 'filename' => 'report.pdf',
            'file_data' => 'data:application/pdf;base64,cGRm'], $body['input'][0]['content'][0]);
        self::assertSame('input_image', $body['input'][0]['content'][1]['type']);
        self::assertSame('input_file', $body['input'][1]['output'][1]['type']);
        self::assertSame('report.pdf', $body['input'][1]['output'][1]['filename']);
    }

    public function testUrlCitationAnnotationsStayWithTheText(): void
    {
        $stream = $this->modelForSse([
            ["type" => "response.output_text.delta", "delta" => "See the source"],
            ["type" => "response.output_text.annotation.added", "annotation" => [
                "type" => "url_citation",
                "title" => "Docs",
                "url" => "https://example.test/docs",
            ]],
            ["type" => "response.output_text.annotation.added", "annotation" => [
                "type" => "file_citation",
                "file_id" => "file_1",
            ]],
            ["type" => "response.output_text.done"],
            ["type" => "response.completed", "response" => []],
        ])->streamAggregated([]);
        iterator_to_array($stream, false);
        $block = $stream->getReturn()->message->content[0];

        self::assertInstanceOf(CitationsBlock::class, $block);
        self::assertSame("See the source", $stream->getReturn()->message->text());
        self::assertSame("Docs", $block->citations[0]["title"]);
        self::assertSame(
            ["web" => ["url" => "https://example.test/docs"]],
            $block->citations[0]["location"],
        );
        self::assertCount(1, $block->citations);
    }

    public function testFailedStreamMapsContextOverflow(): void
    {
        $this->expectException(ContextWindowOverflowError::class);
        iterator_to_array($this->modelForSse([['type' => 'response.failed',
            'response' => ['error' => ['code' => 'context_length_exceeded', 'message' => 'Too many tokens']]]])->stream([]));
    }

    public function testStreamErrorMapsThrottling(): void
    {
        $this->expectException(ModelThrottledError::class);
        iterator_to_array($this->modelForSse([['type' => 'error', 'code' => 'rate_limit_exceeded',
            'message' => 'Rate limit exceeded']])->stream([]));
    }

    public function testHttpErrorMapsThrottling(): void
    {
        $this->expectException(ModelThrottledError::class);
        $model = new OpenAIResponsesModel('key', client: new Client(['handler' => HandlerStack::create(
            new MockHandler([new Response(429, [], '{"error":{"message":"rate limit"}}')]),
        )]));
        iterator_to_array($model->stream([]));
    }

    public function testNonStreamingFailureRaises(): void
    {
        $this->expectException(ModelException::class);
        $model = new OpenAIResponsesModel('key', client: new Client(['handler' => HandlerStack::create(
            new MockHandler([new Response(200, [], '{"status":"failed","error":{"message":"failed"}}')]),
        )]));
        iterator_to_array($model->stream([]));
    }

    public function testTruncatedToolInputRaisesMaxTokensInsteadOfJsonError(): void
    {
        $this->expectException(MaxTokensException::class);
        $stream = $this->modelForSse([
            ['type' => 'response.output_item.added', 'item' => ['type' => 'function_call', 'name' => 'lookup', 'call_id' => 'call-1']],
            ['type' => 'response.function_call_arguments.delta', 'delta' => '{"q":'],
            ['type' => 'response.incomplete', 'response' => ['incomplete_details' => ['reason' => 'max_output_tokens']]],
        ])->streamAggregated([]);
        iterator_to_array($stream);
    }

    public function testMalformedToolInputStillRaisesModelErrorOnNormalStop(): void
    {
        $this->expectException(ModelException::class);
        $stream = $this->modelForSse([
            ['type' => 'response.output_item.added', 'item' => ['type' => 'function_call', 'name' => 'lookup', 'call_id' => 'call-1']],
            ['type' => 'response.function_call_arguments.delta', 'delta' => '{"q":'],
            ['type' => 'response.completed', 'response' => []],
        ])->streamAggregated([]);
        iterator_to_array($stream);
    }

    /** @param list<array<string, mixed>> $events */
    private function modelForSse(array $events): OpenAIResponsesModel
    {
        $body = implode('', array_map(static fn(array $event): string => 'data: ' . Json::encode($event) . "\n\n", $events));

        return new OpenAIResponsesModel('key', client: new Client(['handler' => HandlerStack::create(
            new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]),
        )]));
    }
}
