<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredFuture;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\AwsEventStreamEncoder;
use Strands\Models\CooperativeResponseBody;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\SageMakerModel;
use Strands\Support\Json;

final class CurrentSageMakerStreamingTest extends TestCase
{
    public function testBinaryPayloadPartsStreamBeforeEndAndKeepParallelToolArguments(): void
    {
        $text = self::sse(['content' => 'café']);
        $split = strpos($text, 'é');
        self::assertIsInt($split);
        $split++;
        $first = self::frame(self::sse(['reasoning' => 'Checking']) . substr($text, 0, $split));
        $last = self::frame(substr($text, $split) . "data: {\n"
            . self::sse(['tool_calls' => [
                ['index' => 0, 'id' => 'a', 'function' => ['name' => 'find', 'arguments' => '{"id":']],
                ['index' => 1, 'id' => 'b', 'function' => ['name' => 'find', 'arguments' => '{"id":']],
            ]]) . self::sse(['tool_calls' => ['index' => 1, 'function' => ['arguments' => '2}']]])
            . self::sse(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '1}']]]], 'stop')
            . "data: {\"usage\":{\"prompt_tokens\":8,\"completion_tokens\":2}}\n"
            . "data: [DONE]\n");
        $firstDelta = new DeferredFuture();
        $chunks = (static function () use ($first, $last, $firstDelta): iterable {
            yield substr($first, 0, 5);
            yield substr($first, 5);
            self::assertTrue($firstDelta->getFuture()->isComplete());
            yield substr($last, 0, 21);
            yield substr($last, 21);
        })();
        $body = new ReadableIterableStream($chunks);
        $response = new Response(200, ['Content-Type' => 'application/vnd.amazon.eventstream'], new CooperativeResponseBody($body));
        $model = self::model(new Client(['handler' => HandlerStack::create(new MockHandler([$response]))]));
        $stream = $model->streamAggregated([Message::user('Find two items')]);
        foreach ($stream as $event) {
            if ($event instanceof ModelContentBlockDeltaEvent && ($event->delta['type'] ?? null) === 'reasoningContentDelta') {
                self::assertSame('Checking', $event->delta['text']);
                $firstDelta->complete();
            }
        }
        $result = $stream->getReturn();
        self::assertSame('café', $result->message->text());
        self::assertSame(StopReason::ToolUse, $result->stopReason);
        self::assertEquals([new ToolUseBlock('find', 'a', ['id' => 1]), new ToolUseBlock('find', 'b', ['id' => 2])], $result->message->toolUses());
        self::assertSame(10, $result->metadata?->usage?->totalTokens());
        self::assertTrue($body->isClosed());
    }

    /** @return iterable<string, array{bool}> */
    public static function toolRoles(): iterable
    {
        yield 'ordinary tool results' => [false];
        yield 'user messages requested' => [true];
    }

    #[DataProvider('toolRoles')]
    public function testSendsSeparateToolResultMessagesAndPreservesAssistantText(bool $asUser): void
    {
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], '{"generated_text":"ok"}')]));
        $requests = [];
        $handler->push(Middleware::history($requests));
        $model = self::model(new Client(['handler' => $handler]), ['toolResultsAsUserMessages' => $asUser]);
        iterator_to_array($model->stream([
            Message::user('Find two items'),
            Message::assistant([new TextBlock('I will check.'), new ToolUseBlock('find', 'a'), new ToolUseBlock('find', 'b')]),
            Message::user([
                new ToolResultBlock('a', 'success', [new TextBlock('first')]),
                new ToolResultBlock('b', 'success', [new TextBlock('second')]),
            ]),
        ]), false);
        $wire = Json::decodeObject((string) $requests[0]['request']->getBody());
        $messages = $wire['messages'];
        self::assertIsArray($messages);
        self::assertCount(4, $messages);
        self::assertSame('I will check.', $messages[1]['content']);
        self::assertSame('application/json', $requests[0]['request']->getHeaderLine('x-amzn-sagemaker-accept'));
        self::assertSame($asUser
            ? ['role' => 'user', 'content' => "Tool call ID 'a' returned: first"]
            : ['role' => 'tool', 'tool_call_id' => 'a', 'content' => 'first'], $messages[2]);
        self::assertSame($asUser
            ? ['role' => 'user', 'content' => "Tool call ID 'b' returned: second"]
            : ['role' => 'tool', 'tool_call_id' => 'b', 'content' => 'second'], $messages[3]);
    }

    public function testSageMakerContainerRateLimitMapsToRetryableError(): void
    {
        $response = new Response(424, [], '{"originalStatusCode":429,"originalMessage":"Container busy"}');
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$response])), 'http_errors' => false]);
        $this->expectException(ModelThrottledError::class);
        $this->expectExceptionMessage('Container busy');
        iterator_to_array(self::model($client)->stream([Message::user('hello')]), false);
    }

    /** @param array<string, mixed> $config */
    private static function model(Client $client, array $config = []): SageMakerModel
    {
        return new SageMakerModel('fixture', region: 'us-east-1', accessKeyId: 'test', secretAccessKey: 'test-secret', client: $client, additionalConfig: $config);
    }

    /** @param array<string, mixed> $delta */
    private static function sse(array $delta, ?string $finish = null): string
    {
        return 'data: ' . Json::encode(['choices' => [['delta' => $delta, 'finish_reason' => $finish]]]) . "\n";
    }

    private static function frame(string $payload): string
    {
        $headers = AwsEventStreamEncoder::textHeader(':message-type', 'event') . AwsEventStreamEncoder::textHeader(':event-type', 'PayloadPart');

        return AwsEventStreamEncoder::frame($headers, $payload);
    }
}
