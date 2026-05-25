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
use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Exceptions\JsonValidationError;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Exceptions\SessionError;
use Strands\Exceptions\StrandsException;
use Strands\Exceptions\StructuredOutputError;
use Strands\Exceptions\ToolException;
use Strands\Exceptions\ToolValidationError;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\VideoBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\GeminiModel;
use Strands\Models\Model;
use Strands\Models\OpenAICompatibleModel;
use Strands\Support\Json;
use Strands\Support\Media;

final class MediaProviderExceptionParityTest extends TestCase
{
    public function testMediaHelpersMapMimeTypesAndBase64(): void
    {
        self::assertSame("image/png", Media::toMimeType("PNG"));
        self::assertSame("image/jpeg", Media::toMimeType("jpg"));
        self::assertSame("video/mp4", Media::toMimeType("Mp4"));
        self::assertSame("application/pdf", Media::toMimeType("pdf"));
        self::assertNull(Media::toMimeType("bmp"));

        self::assertSame("png", Media::toMediaFormat("IMAGE/PNG"));
        self::assertSame("jpeg", Media::toMediaFormat("image/jpeg"));
        self::assertNull(Media::toMediaFormat("application/octet-stream"));

        self::assertSame("SGVsbG8=", Media::encodeBase64("Hello"));
        self::assertSame("Hello", Media::decodeBase64("SGVsbG8="));
        self::assertSame(
            "data:text/plain;base64,SGVsbG8=",
            Media::dataUrl("Hello", "text/plain"),
        );
    }

    public function testTypedExceptionTaxonomy(): void
    {
        self::assertInstanceOf(
            ModelException::class,
            new ContextWindowOverflowError("context"),
        );
        self::assertInstanceOf(
            ModelException::class,
            new ModelThrottledError("throttled"),
        );
        self::assertInstanceOf(
            \InvalidArgumentException::class,
            new JsonValidationError("json"),
        );
        self::assertInstanceOf(
            ToolException::class,
            new ToolValidationError("tool"),
        );
        self::assertInstanceOf(
            StrandsException::class,
            new StructuredOutputError("structured"),
        );
        self::assertInstanceOf(
            StrandsException::class,
            new SessionError("session"),
        );
    }

    public function testOpenAICompatibleFormatsImageAndDocumentNatively(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    Json::encode([
                        "choices" => [
                            [
                                "message" => [
                                    "role" => "assistant",
                                    "content" => "ok",
                                ],
                                "finish_reason" => "stop",
                            ],
                        ],
                    ]),
                ),
            ],
            $history,
        );

        $model = new OpenAICompatibleModel(
            "compat-model",
            "https://example.test",
            client: $client,
            additionalConfig: ["streaming" => false],
        );
        $stream = $model->streamAggregated([
            Message::user([
                new TextBlock("see: "),
                new ImageBlock("png", ["bytes" => "Hello"]),
                new DocumentBlock("report.pdf", "pdf", ["bytes" => "PDF"]),
            ]),
        ]);
        iterator_to_array($stream, false);

        $body = $this->requestJson($history[0]);
        $content = $body["messages"][0]["content"];
        self::assertIsArray($content);
        self::assertSame(["type" => "text", "text" => "see: "], $content[0]);
        self::assertSame("image_url", $content[1]["type"]);
        self::assertSame(
            "data:image/png;base64,SGVsbG8=",
            $content[1]["image_url"]["url"],
        );
        self::assertSame("file", $content[2]["type"]);
        self::assertSame(
            "data:application/pdf;base64,UERG",
            $content[2]["file"]["file_data"],
        );
        self::assertSame("report.pdf", $content[2]["file"]["filename"]);
    }

    public function testAnthropicFormatsImageAndDocumentNatively(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    Json::encode([
                        "content" => [["type" => "text", "text" => "ok"]],
                        "stop_reason" => "end_turn",
                    ]),
                ),
            ],
            $history,
        );

        $model = new AnthropicModel(
            apiKey: "anthropic-key",
            client: $client,
            additionalConfig: ["streaming" => false],
        );
        $stream = $model->streamAggregated([
            Message::user([
                new ImageBlock("png", ["bytes" => "Hello"]),
                new DocumentBlock("report.pdf", "pdf", ["bytes" => "PDF"]),
            ]),
        ]);
        iterator_to_array($stream, false);

        $body = $this->requestJson($history[0]);
        $content = $body["messages"][0]["content"];
        self::assertSame("image", $content[0]["type"]);
        self::assertSame("image/png", $content[0]["source"]["media_type"]);
        self::assertSame("SGVsbG8=", $content[0]["source"]["data"]);
        self::assertSame("document", $content[1]["type"]);
        self::assertSame("report.pdf", $content[1]["title"]);
        self::assertSame(
            "application/pdf",
            $content[1]["source"]["media_type"],
        );
        self::assertSame("UERG", $content[1]["source"]["data"]);
    }

    public function testGeminiFormatsImageDocumentAndVideoNatively(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    Json::encode([
                        "candidates" => [
                            [
                                "content" => ["parts" => [["text" => "ok"]]],
                                "finishReason" => "STOP",
                            ],
                        ],
                    ]),
                ),
            ],
            $history,
        );

        $model = new GeminiModel(
            apiKey: "google-key",
            client: $client,
            additionalConfig: ["streaming" => false],
        );
        $stream = $model->streamAggregated([
            Message::user([
                new ImageBlock("png", ["bytes" => "img"]),
                new DocumentBlock("notes.txt", "txt", ["text" => "hello"]),
                new VideoBlock("mp4", ["bytes" => "vid"]),
            ]),
        ]);
        iterator_to_array($stream, false);

        $body = $this->requestJson($history[0]);
        $parts = $body["contents"][0]["parts"];
        self::assertSame("image/png", $parts[0]["inlineData"]["mimeType"]);
        self::assertSame("aW1n", $parts[0]["inlineData"]["data"]);
        self::assertSame("text/plain", $parts[1]["inlineData"]["mimeType"]);
        self::assertSame("aGVsbG8=", $parts[1]["inlineData"]["data"]);
        self::assertSame("video/mp4", $parts[2]["inlineData"]["mimeType"]);
        self::assertSame("dmlk", $parts[2]["inlineData"]["data"]);
    }

    public function testOpenAIThrottlingStatusMapsToTypedException(): void
    {
        $client = $this->mockClient([
            new Response(
                429,
                [],
                Json::encode([
                    "error" => [
                        "message" => "Rate limit exceeded",
                        "code" => "rate_limit_exceeded",
                    ],
                ]),
            ),
        ]);
        $model = new OpenAICompatibleModel(
            "compat-model",
            "https://example.test",
            client: $client,
            additionalConfig: ["streaming" => false],
        );

        $this->expectException(ModelThrottledError::class);
        $this->consume($model);
    }

    public function testOpenAIContextOverflowMapsToTypedException(): void
    {
        $client = $this->mockClient([
            new Response(
                400,
                [],
                Json::encode([
                    "error" => [
                        "message" =>
                            "This model's maximum context length is 8192 tokens.",
                        "code" => "context_length_exceeded",
                    ],
                ]),
            ),
        ]);
        $model = new OpenAICompatibleModel(
            "compat-model",
            "https://example.test",
            client: $client,
            additionalConfig: ["streaming" => false],
        );

        $this->expectException(ContextWindowOverflowError::class);
        $this->consume($model);
    }

    public function testGeminiProviderStatusMapsToTypedException(): void
    {
        $client = $this->mockClient([
            new Response(
                400,
                [],
                Json::encode([
                    "error" => [
                        "status" => "RESOURCE_EXHAUSTED",
                        "message" => "Quota exceeded for requests.",
                    ],
                ]),
            ),
        ]);
        $model = new GeminiModel(
            apiKey: "google-key",
            client: $client,
            additionalConfig: ["streaming" => false],
        );

        $this->expectException(ModelThrottledError::class);
        $this->consume($model);
    }

    private function consume(Model $model): void
    {
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history
     */
    private function mockClient(array $responses, array &$history = []): Client
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(
            Middleware::tap(function (RequestInterface $request) use (
                &$history,
            ): void {
                $history[] = ["request" => $request];
            }),
        );

        return new Client([
            "handler" => $stack,
            "base_uri" => "https://example.test",
        ]);
    }

    /**
     * @param array<string, mixed> $transaction
     * @return array<string, mixed>
     */
    private function requestJson(array $transaction): array
    {
        /** @var RequestInterface $request */
        $request = $transaction["request"];

        return Json::decodeObject((string) $request->getBody());
    }
}
