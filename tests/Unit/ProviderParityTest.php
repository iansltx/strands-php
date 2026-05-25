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
use Strands\Models\LiteLLMModel;
use Strands\Models\LlamaApiModel;
use Strands\Models\LlamaCppModel;
use Strands\Models\MistralModel;
use Strands\Models\OllamaModel;
use Strands\Models\SageMakerModel;
use Strands\Models\WriterModel;

final class ProviderParityTest extends TestCase
{
    public function testOpenAICompatibleProvidersParseChatCompletions(): void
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
                                        "content" => "compatible",
                                    ],
                                    "finish_reason" => "stop",
                                ],
                            ],
                            "usage" => [
                                "prompt_tokens" => 1,
                                "completion_tokens" => 2,
                            ],
                        ],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
                new Response(
                    200,
                    [],
                    json_encode(
                        [
                            "choices" => [
                                [
                                    "message" => [
                                        "role" => "assistant",
                                        "content" => "llama api",
                                    ],
                                    "finish_reason" => "stop",
                                ],
                            ],
                        ],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
                new Response(
                    200,
                    [],
                    json_encode(
                        [
                            "choices" => [
                                [
                                    "message" => [
                                        "role" => "assistant",
                                        "content" => "llama cpp",
                                    ],
                                    "finish_reason" => "stop",
                                ],
                            ],
                        ],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
            ],
            $history,
        );

        $model = new LiteLLMModel("gpt-test", client: $client);
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        self::assertSame("compatible", $stream->getReturn()->message->text());

        $llamaApi = new LlamaApiModel(apiKey: "llama-key", client: $client);
        $stream = $llamaApi->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        self::assertSame("llama api", $stream->getReturn()->message->text());

        $llamaCpp = new LlamaCppModel(client: $client);
        $stream = $llamaCpp->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        self::assertSame("llama cpp", $stream->getReturn()->message->text());

        self::assertSame(
            "/v1/chat/completions",
            $history[0]["request"]->getUri()->getPath(),
        );
        self::assertStringContainsString(
            "Bearer llama-key",
            $history[1]["request"]->getHeaderLine("authorization"),
        );
        self::assertSame(
            "",
            $history[2]["request"]->getHeaderLine("authorization"),
        );
    }

    public function testMistralAndWriterRequireApiKeysButAcceptMockedClients(): void
    {
        $client = $this->mockClient([
            new Response(
                200,
                [],
                json_encode(
                    [
                        "choices" => [
                            [
                                "message" => [
                                    "role" => "assistant",
                                    "content" => "ok",
                                ],
                                "finish_reason" => "stop",
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
            new Response(
                200,
                [],
                json_encode(
                    [
                        "choices" => [
                            [
                                "message" => [
                                    "role" => "assistant",
                                    "content" => "writer",
                                ],
                                "finish_reason" => "stop",
                            ],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
        ]);

        $mistral = new MistralModel(apiKey: "mistral-key", client: $client);
        $stream = $mistral->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        self::assertSame("ok", $stream->getReturn()->message->text());

        $writer = new WriterModel(apiKey: "writer-key", client: $client);
        $stream = $writer->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        self::assertSame("writer", $stream->getReturn()->message->text());
    }

    public function testOllamaModelParsesNonStreamingChatResponse(): void
    {
        $client = $this->mockClient([
            new Response(
                200,
                [],
                json_encode(
                    [
                        "message" => [
                            "role" => "assistant",
                            "content" => "local",
                        ],
                        "prompt_eval_count" => 3,
                        "eval_count" => 4,
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
        ]);

        $model = new OllamaModel(client: $client);
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        self::assertSame("local", $stream->getReturn()->message->text());
    }

    public function testSageMakerModelSignsAndParsesEndpointResponse(): void
    {
        if (str_contains((string) getenv("XDEBUG_MODE"), "coverage")) {
            self::markTestSkipped(
                "SageMaker provider signing test is unstable under Xdebug coverage collection.",
            );
        }

        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    json_encode(
                        ["generated_text" => "sagemaker"],
                        JSON_THROW_ON_ERROR,
                    ),
                ),
            ],
            $history,
        );

        $model = new SageMakerModel(
            endpointName: "endpoint",
            region: "us-east-1",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $client,
        );
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        self::assertSame("sagemaker", $stream->getReturn()->message->text());
        self::assertStringContainsString(
            "AWS4-HMAC-SHA256",
            $history[0]["request"]->getHeaderLine("authorization"),
        );
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history
     * @param-out list<array<string, mixed>> $history
     */
    private function mockClient(array $responses, array &$history = []): Client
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
