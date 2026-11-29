<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Pipeline\Queue;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Strands\Exceptions\ModelException;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\AwsEventStreamDecoder;
use Strands\Models\AwsEventStreamEncoder;
use Strands\Models\BedrockInvokeModelConfig;
use Strands\Models\BedrockModel;
use Strands\Models\CooperativeResponseBody;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\OllamaModel;
use Strands\Support\Json;

final class CurrentProviderBinaryStreamingTest extends TestCase
{
    #[DataProvider('bedrockTransports')]
    public function testBedrockModelsEmitTextBeforeTheNextBinaryFrame(bool $invokeModel): void
    {
        if ($invokeModel) {
            $first = self::anthropicEvent('message_start', ['message' => []])
                . self::anthropicEvent('content_block_start', ['content_block' => ['type' => 'text']])
                . self::anthropicEvent('content_block_delta', ['delta' => ['type' => 'text_delta', 'text' => 'binary text']]);
            $tail = self::anthropicEvent('content_block_stop', []) . self::anthropicEvent('message_stop', []);
        } else {
            $first = self::awsFrame('contentBlockDelta', ['delta' => ['text' => 'binary text']]);
            $tail = self::awsFrame('contentBlockStop', []) . self::awsFrame('messageStop', ['stopReason' => 'end_turn']);
        }
        /** @var Queue<string> $chunks */
        $chunks = new Queue(3);
        $chunks->push(substr($first, 0, 5));
        $chunks->push(substr($first, 5, 7));
        $chunks->push(substr($first, 12));
        $body = new ReadableIterableStream($chunks->iterate());
        $headers = $invokeModel ? ['Content-Type' => 'application/vnd.amazon.eventstream'] : [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, $headers, new CooperativeResponseBody($body))]));
        $client = new Client(['handler' => $handler, 'base_uri' => 'https://bedrock.example.test']);
        $model = $invokeModel
            ? new AnthropicModel(
                modelId: 'anthropic.claude-test',
                client: $client,
                additionalConfig: ['maxTokens' => 64],
                bedrock: new BedrockInvokeModelConfig(region: 'us-east-1', accessKeyId: 'test', secretAccessKey: 'test-secret'),
            )
            : new BedrockModel('anthropic.claude-test', region: 'us-east-1', accessKeyId: 'test', secretAccessKey: 'test-secret', client: $client);
        $stream = $model->streamAggregated([Message::user('task')]);
        $sawText = false;
        $readTimedOut = false;
        $timeout = EventLoop::delay(1, static function () use ($chunks, $tail, &$readTimedOut): void {
            $readTimedOut = true;
            $chunks->push($tail);
            $chunks->complete();
        });

        try {
            foreach ($stream as $event) {
                if ($event instanceof ModelContentBlockDeltaEvent && ($event->delta['text'] ?? null) === 'binary text') {
                    self::assertFalse($readTimedOut);
                    EventLoop::cancel($timeout);
                    $chunks->push($tail);
                    $chunks->complete();
                    $sawText = true;
                }
            }
        } finally {
            EventLoop::cancel($timeout);
        }

        self::assertTrue($sawText);
        self::assertSame('binary text', $stream->getReturn()->message->text());
        self::assertTrue($body->isClosed());
    }

    /** @return iterable<string, array{bool}> */
    public static function bedrockTransports(): iterable
    {
        yield 'Converse Stream recognized by its prelude' => [false];
        yield 'Anthropic InvokeModel response stream' => [true];
    }

    public function testBinaryStreamChecksItsTrailingFrameAfterDeliveringEarlierEvents(): void
    {
        $first = self::awsFrame('contentBlockDelta', ['delta' => ['text' => 'first']]);
        $last = self::awsFrame('messageStop', ['stopReason' => 'end_turn']);
        $events = AwsEventStreamDecoder::streamChunks([substr($first, 0, 17), substr($first, 17) . substr($last, 0, -2)]);

        self::assertSame(['contentBlockDelta' => ['delta' => ['text' => 'first']]], Json::decodeObject($events->current()));
        $this->expectException(ModelException::class);
        $this->expectExceptionMessage('Truncated AWS event stream frame.');
        $events->next();
    }

    public function testOllamaStreamsReasoningBeforeTextAndLeavesItOutOfTheNextRequest(): void
    {
        $reads = new \ArrayObject(['first line']);
        $chunks = (static function () use ($reads): \Generator {
            yield '{"message":{"think';
            yield 'ing":"plan "},"done":false}' . "\r";
            $reads->append('tail');
            yield "\n" . '{"message":{"thinking":"first","content":"answer"},"done":true,"done_reason":"stop","eval_count":5}' . "\n";
        })();
        $body = new ReadableIterableStream($chunks);
        $history = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], new CooperativeResponseBody($body))]));
        $handler->push(Middleware::history($history));
        $model = new OllamaModel(client: new Client(['handler' => $handler]), additionalConfig: ['think' => true]);
        $stream = $model->streamAggregated([
            Message::user('task'),
            Message::assistant([new ReasoningBlock('reasoning from a prior request'), new TextBlock('earlier text')]),
            Message::user('latest'),
        ]);

        foreach ($stream as $event) {
            if ($event instanceof ModelContentBlockDeltaEvent && ($event->delta['text'] ?? null) === 'plan ') {
                self::assertSame('reasoningContentDelta', $event->delta['type']);
                self::assertSame(['first line'], $reads->getArrayCopy());
            }
        }

        $result = $stream->getReturn();
        self::assertEquals([new ReasoningBlock('plan first'), new TextBlock('answer')], $result->message->content);
        self::assertSame(5, $result->metadata?->usage?->outputTokens);
        $request = (string) $history[0]['request']->getBody();
        self::assertStringNotContainsString('reasoning from a prior request', $request);
        self::assertTrue(Json::decodeObject($request)['think']);
        self::assertTrue($body->isClosed());
    }

    /** @param array<string, mixed> $payload */
    private static function anthropicEvent(string $type, array $payload): string
    {
        return self::awsFrame('chunk', ['bytes' => base64_encode(Json::encode(['type' => $type] + $payload))]);
    }

    /** @param array<string, mixed> $payload */
    private static function awsFrame(string $type, array $payload): string
    {
        return AwsEventStreamEncoder::frame(
            AwsEventStreamEncoder::textHeader(':message-type', 'event') . AwsEventStreamEncoder::textHeader(':event-type', $type),
            Json::encode($payload),
        );
    }
}
