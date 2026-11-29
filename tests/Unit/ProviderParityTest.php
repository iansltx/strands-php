<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use PHPUnit\Framework\TestCase;
use Strands\Harness\ModelResolver;
use Strands\Messages\CachePointBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Models\LiteLLMModel;
use Strands\Models\LlamaApiModel;
use Strands\Models\LlamaCppModel;
use Strands\Models\MistralModel;
use Strands\Models\OllamaModel;
use Strands\Models\OpenAIModel;
use Strands\Models\SageMakerModel;
use Strands\Models\StreamOptions;
use Strands\Models\WriterModel;
use Strands\Support\Json;

final class ProviderParityTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function textSystemPromptProviders(): iterable
    {
        yield 'Chat Completions' => ['chat', ['choices' => [['message' => ['content' => 'ok']]]], 'first second'];
        yield 'Gemini' => ['gemini', ['candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]], 'first second'];
        yield 'SageMaker' => ['sagemaker', ['generated_text' => 'ok'], "first \nsecond"];
        yield 'Ollama' => ['ollama', ['message' => ['content' => 'ok']], "first \nsecond"];
    }

    /** @param array<string, mixed> $response */
    #[DataProvider('textSystemPromptProviders')]
    #[WithEnvironmentVariable('GOOGLE_API_KEY', 'test-key')]
    public function testTextOnlyProvidersPreserveStructuredSystemPromptText(string $provider, array $response, string $text): void
    {
        $history = [];
        $client = $this->mockClient([new Response(200, [], Json::encode($response))], $history);
        $model = match ($provider) {
            'chat' => new OpenAIModel(client: $client),
            'gemini' => ModelResolver::resolve('google/gemini-3.5-flash', effort: 'low', client: $client),
            'ollama' => new OllamaModel(client: $client),
            'sagemaker' => new SageMakerModel(
                'test-endpoint',
                region: 'us-east-1',
                accessKeyId: 'test-key',
                secretAccessKey: 'test-secret',
                client: $client,
                additionalConfig: ['streaming' => false],
            ),
            default => throw new \InvalidArgumentException('Unknown test model.'),
        };
        $options = new StreamOptions(systemPrompt: [new TextBlock('first '), new CachePointBlock(), new TextBlock('second')]);
        iterator_to_array($model->stream([Message::user('go')], $options), false);

        $body = Json::decodeObject((string) $history[0]['request']->getBody());
        if ($provider === 'gemini') {
            self::assertSame(['parts' => [['text' => $text]]], $body['systemInstruction']);
            self::assertSame(['thinkingLevel' => 'LOW'], $body['generationConfig']['thinkingConfig']);
        } else {
            self::assertSame(['role' => 'system', 'content' => $text], $body['messages'][0]);
            if ($provider === 'sagemaker') {
                self::assertSame($text, $body['system']);
            }
        }
    }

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
