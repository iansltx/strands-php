<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Pipeline\Queue;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Strands\Agent\CancellationAwareModelStream;
use Strands\Agent\CancellationToken;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\AnthropicModel;
use Strands\Models\CooperativeResponseBody;
use Strands\Models\GeminiModel;
use Strands\Models\Model;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\StreamOptions;

final class CurrentProviderSseStreamingTest extends TestCase
{
    #[DataProvider('providerFrames')]
    public function testProviderEmitsTextBeforeReadingTheRestOfTheResponse(
        string $provider,
        string $first,
        string $last,
        bool $includeContentType,
    ): void {
        $reads = new \ArrayObject(['prefix']);
        $chunks = (static function () use ($first, $last, $reads): \Generator {
            yield substr($first, 0, 2);
            yield substr($first, 2);
            $reads->append('tail');
            yield $last;
        })();
        $body = new ReadableIterableStream($chunks);
        $headers = $includeContentType ? ['Content-Type' => 'text/event-stream; charset=utf-8'] : [];
        $model = self::model($provider, self::client($body, $headers));
        $stream = $model->streamAggregated([Message::user('task')]);
        $sawDelta = false;

        foreach ($stream as $event) {
            if ($event instanceof ModelContentBlockDeltaEvent && ($event->delta['text'] ?? null) === 'hello') {
                self::assertSame(['prefix'], $reads->getArrayCopy(), 'Text must be visible while the provider still has data to send.');
                $sawDelta = true;
            }
        }

        self::assertTrue($sawDelta);
        self::assertSame(['prefix', 'tail'], $reads->getArrayCopy());
        self::assertSame('hello', $stream->getReturn()->message->text());
        self::assertTrue($body->isClosed());
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function providerFrames(): iterable
    {
        yield 'OpenAI Chat with split field prefix' => [
            'chat',
            'data: {"choices":[{"delta":{"content":"hello"}}]}' . "\r\r",
            'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}' . "\r\n\r\ndata: [DONE]\r\n\r\n",
            false,
        ];
        yield 'OpenAI Responses with multiline JSON data' => [
            'responses',
            "\xef\xbb\xbf: keep-alive\r\n\r\nevent: response.output_text.delta\r\ndata: {\r\ndata: \"delta\":\"hello\"}\r\n\r\n",
            'data: {"type":"response.completed","response":{"status":"completed"}}' . "\n\n",
            false,
        ];
        yield 'Anthropic Messages' => [
            'anthropic',
            "data: {\"type\":\"message_start\",\"message\":{}}\n\n"
            . "data: {\"type\":\"content_block_start\",\"content_block\":{\"type\":\"text\"}}\n\n"
            . "data: {\"type\":\"content_block_delta\",\"delta\":{\"type\":\"text_delta\",\"text\":\"hello\"}}\n\n",
            "data: {\"type\":\"content_block_stop\"}\n\ndata: {\"type\":\"message_stop\"}\n\n",
            true,
        ];
        yield 'Gemini SSE' => [
            'gemini',
            'data: {"candidates":[{"content":{"parts":[{"text":"hello"}]}}]}' . "\n\n",
            'data: {"candidates":[{"finishReason":"STOP"}]}' . "\n\n",
            true,
        ];
    }

    public function testChatCompletesTheToolBlocksBeforeReadingItsUsageTrailer(): void
    {
        /** @var Queue<string> $parts */
        $parts = new Queue(1);
        $parts->push('data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"first",'
            . '"function":{"name":"lookup","arguments":"{}"}}]},"finish_reason":"tool_calls"}]}' . "\n\n");
        $body = new ReadableIterableStream($parts->iterate());
        $model = self::model('chat', self::client($body, ['Content-Type' => 'text/event-stream']));
        $stream = $model->streamAggregated([Message::user('task')]);
        $stopped = false;
        $timedOut = false;
        $timeout = EventLoop::delay(1, static function () use ($parts, &$timedOut): void {
            $timedOut = true;
            $parts->complete();
        });
        try {
            foreach ($stream as $event) {
                if ($event instanceof ModelMessageStopEvent) {
                    self::assertFalse($timedOut);
                    self::assertSame(StopReason::ToolUse, $event->stopReason);
                    $stopped = true;
                    $parts->push("data: {\"choices\":[],\"usage\":{\"prompt_tokens\":20,\"completion_tokens\":8}}\n\ndata: [DONE]\n\n");
                    $parts->complete();
                }
            }
        } finally {
            EventLoop::cancel($timeout);
        }

        self::assertTrue($stopped);
        self::assertSame(20, $stream->getReturn()->metadata?->usage?->inputTokens);
        self::assertSame('first', $stream->getReturn()->message->toolUses()[0]->toolUseId);
    }

    public function testCancelInterruptsACooperativeProviderReadAndClosesItsBody(): void
    {
        /** @var Queue<string> $chunks */
        $chunks = new Queue(1);
        $chunks->push('data: {"choices":[{"delta":{"content":"visible"}}]}' . "\n\n");
        $body = new ReadableIterableStream($chunks->iterate());
        $model = self::model('chat', self::client($body, ['Content-Type' => 'text/event-stream']));
        $signal = new CancellationToken();
        $stream = (new CancellationAwareModelStream($model))->streamAggregated(
            [Message::user('task')],
            new StreamOptions(cancellationSignal: $signal),
        );
        $readTimedOut = false;
        $timeout = EventLoop::delay(1, static function () use ($chunks, &$readTimedOut): void {
            $readTimedOut = true;
            $chunks->complete();
        });
        try {
            foreach ($stream as $event) {
                if ($event instanceof ModelContentBlockDeltaEvent) {
                    EventLoop::delay(0.01, $signal->cancel(...));
                }
            }
        } finally {
            EventLoop::cancel($timeout);
        }

        self::assertFalse($readTimedOut);
        self::assertTrue($body->isClosed());
        self::assertSame(StopReason::Cancelled, $stream->getReturn()->stopReason);
    }

    /** @param array<string, string> $headers */
    private static function client(ReadableIterableStream $body, array $headers): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, $headers, new CooperativeResponseBody($body)),
        ]))]);
    }

    private static function model(string $provider, ClientInterface $client): Model
    {
        return match ($provider) {
            'chat' => new OpenAIModel('test-key', client: $client, additionalConfig: ['streaming' => true]),
            'responses' => new OpenAIResponsesModel('test-key', client: $client, additionalConfig: ['streaming' => true]),
            'anthropic' => new AnthropicModel('test-key', client: $client, additionalConfig: ['streaming' => true]),
            'gemini' => new GeminiModel('test-key', client: $client, additionalConfig: ['streaming' => true]),
            default => throw new \InvalidArgumentException('Unknown test provider ' . $provider),
        };
    }
}
