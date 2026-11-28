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
use Strands\Exceptions\ContextWindowOverflowException;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\Message;
use Strands\Models\AnthropicModel;
use Strands\Models\AwsEventStreamDecoder;
use Strands\Models\BedrockInvokeModelConfig;
use Strands\Models\BedrockModel;
use Strands\Support\Json;

final class AwsEventStreamDecoderTest extends TestCase
{
    public function testAnthropicStreamsBedrockInvokeModelChunks(): void
    {
        $body = '';
        $frames = [
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 4]]],
            ['type' => 'content_block_start', 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'Bedrock Claude']],
            ['type' => 'content_block_stop'],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]],
            ['type' => 'message_stop'],
        ];
        foreach ($frames as $event) {
            $body .= $this->frame(
                [':message-type' => 'event', ':event-type' => 'chunk'],
                ['bytes' => base64_encode(Json::encode($event))],
            );
        }
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['content-type' => 'application/vnd.amazon.eventstream'], $body),
        ]));
        $requests = [];
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));
        $model = new AnthropicModel(
            modelId: 'global.anthropic.claude-opus-5-5',
            client: new Client(['handler' => $stack]),
            additionalConfig: ['betas' => ['thinking-block-binding-2026-05-01']],
            bedrock: new BedrockInvokeModelConfig(
                region: 'us-west-2',
                endpoint: 'https://bedrock-runtime.us-west-2.amazonaws.com',
                accessKeyId: 'test-access',
                secretAccessKey: 'test-secret',
            ),
        );
        $stream = $model->streamAggregated([Message::user('Say hello')]);
        iterator_to_array($stream, false);
        self::assertSame('Bedrock Claude', $stream->getReturn()->message->text());
        self::assertSame(6, $stream->getReturn()->metadata?->usage?->totalTokens());
        $request = $requests[0];
        self::assertSame('bedrock-runtime.us-west-2.amazonaws.com', $request->getUri()->getHost());
        self::assertSame('/model/global.anthropic.claude-opus-5-5/invoke-with-response-stream', $request->getUri()->getPath());
        self::assertStringContainsString('Credential=test-access/', $request->getHeaderLine('authorization'));
        self::assertSame('application/json', $request->getHeaderLine('x-amzn-bedrock-accept'));
        $payload = Json::decodeObject((string) $request->getBody());
        self::assertSame('bedrock-2023-05-31', $payload['anthropic_version']);
        self::assertSame(['thinking-block-binding-2026-05-01'], $payload['anthropic_beta']);
        self::assertArrayNotHasKey('model', $payload);
        self::assertArrayNotHasKey('stream', $payload);
    }

    public function testMidstreamThrottlePreservesEarlierEvents(): void
    {
        $body = $this->frame([':message-type' => 'event', ':event-type' => 'messageStart'], ['role' => 'assistant'])
            . $this->frame([':message-type' => 'exception', ':exception-type' => 'throttlingException'], ['message' => 'retry']);
        $events = AwsEventStreamDecoder::streamEvents($body);
        self::assertSame('{"messageStart":{"role":"assistant"}}', $events->current());
        $this->expectException(ModelThrottledError::class);
        $events->next();
    }

    public function testFramesDecodeIntoBedrockEvents(): void
    {
        $body = $this->frame([
            ":message-type" => "event",
            ":event-type" => "messageStart",
        ], ["role" => "assistant"], true)
            . $this->frame([
                ":message-type" => "event",
                ":event-type" => "contentBlockDelta",
            ], ["delta" => ["text" => "hi"]])
            . $this->frame([
                ":message-type" => "event",
                ":event-type" => "initial-response",
            ], []);

        self::assertTrue(AwsEventStreamDecoder::shouldDecode($body));
        self::assertSame(
            [
                Json::encode(["messageStart" => ["role" => "assistant"]]),
                Json::encode(["contentBlockDelta" => ["delta" => ["text" => "hi"]]]),
            ],
            AwsEventStreamDecoder::bedrockEvents($body),
        );
    }

    public function testJsonBodiesAreNotTreatedAsBinaryFrames(): void
    {
        $json = Json::encode(["output" => ["message" => ["content" => [["text" => "ok"]]]]]);

        self::assertFalse(AwsEventStreamDecoder::shouldDecode(
            $json,
            "application/vnd.amazon.eventstream",
        ));
    }

    public function testTruncatedFramesAreRejected(): void
    {
        $frame = $this->frame([
            ":message-type" => "event",
            ":event-type" => "messageStop",
        ], ["stopReason" => "end_turn"]);

        $this->expectException(ModelException::class);
        $this->expectExceptionMessage("Truncated AWS event stream");
        AwsEventStreamDecoder::bedrockEvents(substr($frame, 0, 20));
    }

    public function testInvalidPreludeChecksumIsRejected(): void
    {
        $frame = $this->frame([
            ":message-type" => "event",
            ":event-type" => "messageStop",
        ], ["stopReason" => "end_turn"]);
        $frame[8] = $frame[8] === "\0" ? "\x01" : "\0";

        $this->expectException(ModelException::class);
        $this->expectExceptionMessage("prelude checksum");
        AwsEventStreamDecoder::bedrockEvents($frame);
    }

    public function testInvalidMessageChecksumIsRejected(): void
    {
        $frame = $this->frame([
            ":message-type" => "event",
            ":event-type" => "messageStop",
        ], ["stopReason" => "end_turn"]);
        $last = strlen($frame) - 1;
        $frame[$last] = $frame[$last] === "\0" ? "\x01" : "\0";

        $this->expectException(ModelException::class);
        $this->expectExceptionMessage("message checksum");
        AwsEventStreamDecoder::bedrockEvents($frame);
    }

    public function testServiceExceptionsSurfaceAndOverflowIsClassified(): void
    {
        $validation = $this->frame([
            ":message-type" => "exception",
            ":exception-type" => "validationException",
        ], ["message" => "bad request"]);

        try {
            AwsEventStreamDecoder::bedrockEvents($validation);
            self::fail("Validation exceptions should surface.");
        } catch (ModelException $exception) {
            self::assertStringContainsString("validationException", $exception->getMessage());
            self::assertStringContainsString("bad request", $exception->getMessage());
            self::assertNotInstanceOf(ContextWindowOverflowException::class, $exception);
        }

        $overflow = $this->frame([
            ":message-type" => "exception",
            ":exception-type" => "validationException",
        ], ["message" => "Input is too long for requested model"]);

        $this->expectException(ContextWindowOverflowException::class);
        AwsEventStreamDecoder::bedrockEvents($overflow);
    }

    public function testBedrockStreamsBinaryEventFrames(): void
    {
        $body = $this->frame([
            ":message-type" => "event",
            ":event-type" => "contentBlockDelta",
        ], ["delta" => ["text" => "hi"]])
            . $this->frame([
                ":message-type" => "event",
                ":event-type" => "contentBlockStop",
            ], [])
            . $this->frame([
                ":message-type" => "event",
                ":event-type" => "messageStop",
            ], ["stopReason" => "end_turn"]);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ["Content-Type" => "application/vnd.amazon.eventstream"], $body),
        ]));
        $stack->push(Middleware::mapRequest(
            function (\Psr\Http\Message\RequestInterface $request) use (&$history): \Psr\Http\Message\RequestInterface {
                $history[] = $request;

                return $request;
            },
        ));
        $model = new BedrockModel(
            modelId: "anthropic.claude-test",
            region: "us-west-2",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: new Client(["handler" => $stack, "base_uri" => "https://example.test"]),
        );
        $stream = $model->streamAggregated([Message::user("hello")]);
        iterator_to_array($stream);

        self::assertSame("hi", $stream->getReturn()->message->text());
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $payload
     */
    private function frame(array $headers, array $payload, bool $withBoolHeader = false): string
    {
        $encodedHeaders = "";
        if ($withBoolHeader) {
            $encodedHeaders .= chr(strlen(":flag")) . ":flag" . chr(0);
        }
        foreach ($headers as $name => $value) {
            $nameLength = strlen($name);
            $valueLength = strlen($value);
            if ($nameLength > 255 || $valueLength > 65535) {
                throw new \InvalidArgumentException("Header does not fit in an event stream frame.");
            }
            $encodedHeaders .= chr($nameLength)
                . $name
                . chr(7)
                . pack("n", $valueLength)
                . $value;
        }
        $payloadBytes = $payload === [] ? "" : Json::encode($payload);
        $total = 16 + strlen($encodedHeaders) + strlen($payloadBytes);
        $prelude = pack("N", $total) . pack("N", strlen($encodedHeaders));
        $checksum = crc32($prelude) & 0xffffffff;
        self::assertSame(hash("crc32b", $prelude), sprintf("%08x", $checksum));
        $message = $prelude . pack("N", $checksum) . $encodedHeaders . $payloadBytes;

        return $message . pack("N", crc32($message) & 0xffffffff);
    }
}
