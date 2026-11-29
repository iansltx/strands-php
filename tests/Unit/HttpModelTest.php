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
use Strands\Messages\StopReason;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\GeminiModel;
use Strands\Models\OpenAIModel;
use Strands\Models\StreamOptions;
use Strands\Tools\ToolSpec;

final class HttpModelTest extends TestCase
{
    public function testOpenAIModelUsesGuzzleAndParsesToolCalls(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    json_encode(
                        [
                            "choices" => [
                                [
                                    "message" => [
                                        "role" => "assistant",
                                        "content" => "checking",
                                        "tool_calls" => [
                                            [
                                                "id" => "call-1",
                                                "type" => "function",
                                                "function" => [
                                                    "name" => "lookup",
                                                    "arguments" =>
                                                        '{"q":"php"}',
                                                ],
                                            ],
                                        ],
                                    ],
                                    "finish_reason" => "tool_calls",
                                ],
                            ],
                            "usage" => [
                                "prompt_tokens" => 5,
                                "completion_tokens" => 6,
                            ],
                        ],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
            ],
            $history,
        );
        $model = new OpenAIModel(apiKey: "test-key", client: $client);
        $stream = $model->streamAggregated(
            [Message::user("search")],
            new StreamOptions(toolSpecs: [new ToolSpec("lookup", "Searches.")]),
        );
        iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertSame(StopReason::ToolUse, $result->stopReason);
        self::assertSame("lookup", $result->message->toolUses()[0]->name);
        self::assertSame(
            ["q" => "php"],
            $result->message->toolUses()[0]->input,
        );
        self::assertSame(
            "/v1/chat/completions",
            $history[0]["request"]->getUri()->getPath(),
        );
        self::assertStringContainsString(
            "Bearer test-key",
            $history[0]["request"]->getHeaderLine("Authorization"),
        );
    }

    public function testAnthropicModelParsesTextAndToolUse(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    json_encode(
                        [
                            "content" => [
                                [
                                    "type" => "text",
                                    "text" => "I will call a tool.",
                                ],
                                [
                                    "type" => "tool_use",
                                    "id" => "toolu_1",
                                    "name" => "weather",
                                    "input" => ["city" => "Paris"],
                                ],
                            ],
                            "stop_reason" => "tool_use",
                            "usage" => [
                                "input_tokens" => 3,
                                "output_tokens" => 4,
                            ],
                        ],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
            ],
            $history,
        );
        $model = new AnthropicModel(apiKey: "test-key", client: $client);
        $stream = $model->streamAggregated([Message::user("weather")]);
        iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertSame("I will call a tool.", $result->message->text());
        self::assertSame("weather", $result->message->toolUses()[0]->name);
        self::assertSame(
            "2026-10-21",
            $history[0]["request"]->getHeaderLine("anthropic-version"),
        );
    }

    public function testGeminiModelParsesText(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    json_encode(
                        [
                            "candidates" => [
                                [
                                    "content" => [
                                        "parts" => [
                                            ["text" => "hello from gemini"],
                                        ],
                                    ],
                                    "finishReason" => "STOP",
                                ],
                            ],
                            "usageMetadata" => [
                                "promptTokenCount" => 1,
                                "candidatesTokenCount" => 2,
                            ],
                        ],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
            ],
            $history,
        );
        $model = new GeminiModel(apiKey: "test-key", client: $client);
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        self::assertSame(
            "hello from gemini",
            $stream->getReturn()->message->text(),
        );
        self::assertStringContainsString(
            "key=test-key",
            (string) $history[0]["request"]->getUri(),
        );
    }

    public function testBedrockModelSignsAndParsesConverseResponse(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    json_encode(
                        [
                            "output" => [
                                "message" => [
                                    "content" => [["text" => "from bedrock"]],
                                ],
                            ],
                            "stopReason" => "end_turn",
                            "usage" => [
                                "inputTokens" => 7,
                                "outputTokens" => 8,
                            ],
                        ],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
            ],
            $history,
        );
        $model = new BedrockModel(
            modelId: "anthropic.claude-test",
            region: "us-west-2",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $client,
        );
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        self::assertSame("from bedrock", $stream->getReturn()->message->text());
        self::assertStringContainsString(
            "AWS4-HMAC-SHA256",
            $history[0]["request"]->getHeaderLine("authorization"),
        );
        self::assertSame(
            "application/json",
            $history[0]["request"]->getHeaderLine("content-type"),
        );
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history
     * @param-out list<array<string, mixed>> $history
     */
    private function mockClient(array $responses, array &$history): Client
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        return new Client([
            "handler" => $stack,
            "base_uri" => "https://example.test",
        ]);
    }
}
