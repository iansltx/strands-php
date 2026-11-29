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
use Strands\Messages\CachePointBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\S3Location;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\LlamaCppModel;
use Strands\Models\MistralModel;
use Strands\Models\OpenAICompatibleModel;
use Strands\Models\SageMakerModel;
use Strands\Support\Json;

final class UpstreamOpenAICompatibleTest extends TestCase
{
    public function testChatRequestsSkipUnsupportedBlocksAndPreserveToolMedia(): void
    {
        $this->expectErrorLog();
        $history = [];
        $model = new OpenAICompatibleModel(
            "compat-model",
            "https://example.test",
            client: $this->mockClient($history),
            additionalConfig: ["streaming" => false],
        );
        $stream = $model->streamAggregated([
            Message::user([
                new TextBlock("keep"),
                new CachePointBlock(),
                new ReasoningBlock("secret"),
                new ImageBlock("png", [
                    "location" => new S3Location("s3://bucket/key"),
                ]),
            ]),
            new Message(Role::User, [new CachePointBlock()]),
            Message::assistant([
                new ReasoningBlock("hidden"),
                new TextBlock("call"),
                new ToolUseBlock("lookup", "call_1", ["q" => "x"]),
            ]),
            new Message(Role::User, [
                new ToolResultBlock("call_1", "success", [
                    new TextBlock("see"),
                    new DocumentBlock("report", "pdf", ["bytes" => "PDF"]),
                    new ImageBlock("png", ["bytes" => "Hello"]),
                ]),
            ]),
        ]);
        iterator_to_array($stream, false);

        $messages = $this->requestJson($history[0])["messages"];
        self::assertSame(
            [
                ["role" => "user", "content" => "keep"],
                [
                    "role" => "assistant",
                    "content" => "call",
                    "tool_calls" => [
                        [
                            "id" => "call_1",
                            "type" => "function",
                            "function" => [
                                "name" => "lookup",
                                "arguments" => '{"q":"x"}',
                            ],
                        ],
                    ],
                ],
                [
                    "role" => "tool",
                    "tool_call_id" => "call_1",
                    "content" => [
                        ["type" => "text", "text" => "see"],
                        [
                            "type" => "file",
                            "file" => [
                                "file_data" => "data:application/pdf;base64,UERG",
                                "filename" => "report.pdf",
                            ],
                        ],
                        [
                            "type" => "text",
                            "text" =>
                                "Tool successfully returned an image. The image is being provided in the following user message.",
                        ],
                    ],
                ],
                [
                    "role" => "user",
                    "content" => [
                        [
                            "type" => "image_url",
                            "image_url" => [
                                "url" => "data:image/png;base64,SGVsbG8=",
                                "detail" => "auto",
                            ],
                        ],
                    ],
                ],
            ],
            $messages,
        );
    }

    public function testStreamingAndNonStreamingResponsesKeepReasoningAndTrailingUsage(): void
    {
        $history = [];
        $model = new OpenAICompatibleModel(
            "compat-model",
            "https://example.test",
            client: $this->mockClient($history, implode("\n\n", [
                'data: {"choices":[{"delta":{"reasoning_content":"think"}}]}',
                'data: {"choices":[{"delta":{"content":"answer"},"finish_reason":"stop"}]}',
                'data: {"usage":{"prompt_tokens":3,"completion_tokens":4}}',
                "data: [DONE]",
            ])),
        );
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        $result = $stream->getReturn();
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[0]);
        self::assertSame("think", $result->message->content[0]->text);
        self::assertInstanceOf(TextBlock::class, $result->message->content[1]);
        self::assertSame("answer", $result->message->text());
        self::assertSame(7, $result->metadata?->usage?->totalTokens());

        $nonStreaming = new OpenAICompatibleModel(
            "compat-model",
            "https://example.test",
            client: $this->mockClient($history, Json::encode([
                "choices" => [[
                    "message" => [
                        "role" => "assistant",
                        "content" => "done",
                        "reasoning" => "because",
                    ],
                    "finish_reason" => "stop",
                ]],
            ])),
            additionalConfig: ["streaming" => false],
        );
        $stream = $nonStreaming->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        $result = $stream->getReturn();
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[0]);
        self::assertSame("because", $result->message->content[0]->text);
        self::assertSame("done", $result->message->text());
    }

    public function testMistralFormatsImagesTextAndToolNames(): void
    {
        $history = [];
        $model = new MistralModel(
            "mistral-key",
            "pixtral-12b-latest",
            client: $this->mockClient($history),
            additionalConfig: ["streaming" => false],
        );
        $stream = $model->streamAggregated([
            Message::user([new TextBlock("First"), new TextBlock("Second")]),
            Message::user([
                new TextBlock("Before"),
                new ImageBlock("png", ["bytes" => "Hello"]),
                new TextBlock("After"),
            ]),
            new Message(Role::User, [
                new ToolResultBlock("lookup_1", "success", [
                    new TextBlock("done"),
                    new JsonBlock(["a" => 1]),
                    new ImageBlock("png", ["bytes" => "Hello"]),
                ]),
            ]),
        ]);
        iterator_to_array($stream, false);

        self::assertSame(
            [
                ["role" => "user", "content" => "First Second"],
                [
                    "role" => "user",
                    "content" => [
                        ["type" => "text", "text" => "Before"],
                        [
                            "type" => "image_url",
                            "image_url" => "data:image/png;base64,SGVsbG8=",
                        ],
                        ["type" => "text", "text" => "After"],
                    ],
                ],
                [
                    "role" => "tool",
                    "name" => "lookup",
                    "tool_call_id" => "lookup_1",
                    "content" => "done\n" . '{"a":1}',
                ],
            ],
            $this->requestJson($history[0])["messages"],
        );
    }

    public function testLlamaCppHoistsSamplerParametersToTheTopLevel(): void
    {
        $history = [];
        $model = new LlamaCppModel(
            client: $this->mockClient($history),
            additionalConfig: [
                "streaming" => false,
                "params" => ["top_k" => 40, "grammar" => 'root ::= "hi"'],
                "additionalRequestFields" => [
                    "extra_body" => ["min_p" => 0.05, "temperature" => 0.2],
                ],
            ],
        );
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        $body = $this->requestJson($history[0]);
        self::assertSame(40, $body["top_k"]);
        self::assertSame('root ::= "hi"', $body["grammar"]);
        self::assertSame(0.05, $body["min_p"]);
        self::assertSame(["temperature" => 0.2], $body["extra_body"]);
    }

    public function testSageMakerParsesBatchedSseEventsAndReasoning(): void
    {
        $history = [];
        $model = new SageMakerModel(
            endpointName: "endpoint",
            region: "us-east-1",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $this->mockClient($history, implode("\n", [
                'data: {"choices":[{"delta":{"reasoning":"why"}}]}',
                "data: {",
                'data: {"choices":[{"delta":{"content":"one"}}]}',
                'data: {"choices":[{"delta":{"content":"two"},"finish_reason":"stop"}]}',
                'data: {"usage":{"prompt_tokens":1,"completion_tokens":2}}',
            ])),
        );
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        $result = $stream->getReturn();
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[0]);
        self::assertSame("why", $result->message->content[0]->text);
        self::assertSame("onetwo", $result->message->text());
        self::assertSame(3, $result->metadata?->usage?->totalTokens());

        $nonStreaming = new SageMakerModel(
            endpointName: "endpoint",
            region: "us-east-1",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $this->mockClient($history, Json::encode([
                "choices" => [[
                    "message" => [
                        "content" => "done",
                        "reasoning_content" => "because",
                    ],
                    "finish_reason" => "stop",
                ]],
            ])),
            additionalConfig: ["streaming" => false],
        );
        $stream = $nonStreaming->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        $result = $stream->getReturn();
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[0]);
        self::assertSame("because", $result->message->content[0]->text);
        self::assertSame("done", $result->message->text());
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private function mockClient(array &$history, string $body = ""): Client
    {
        if ($body === "") {
            $body = Json::encode([
                "choices" => [[
                    "message" => ["role" => "assistant", "content" => "ok"],
                    "finish_reason" => "stop",
                ]],
            ]);
        }
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], $body),
        ]));
        $stack->push(
            Middleware::mapRequest(function (
                RequestInterface $request,
            ) use (&$history): RequestInterface {
                $history[] = ["request" => $request];

                return $request;
            }),
        );

        return new Client(["handler" => $stack]);
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function requestJson(array $entry): array
    {
        $request = $entry["request"];
        self::assertInstanceOf(RequestInterface::class, $request);

        return Json::decodeObject((string) $request->getBody());
    }
}
