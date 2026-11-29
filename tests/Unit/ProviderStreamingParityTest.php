<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\StateStore;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\CacheConfig;
use Strands\Models\GeminiModel;
use Strands\Models\LlamaCppModel;
use Strands\Models\OllamaModel;
use Strands\Models\OpenAICompatibleModel;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\SageMakerModel;
use Strands\Models\StreamOptions;
use Strands\Tools\ToolSpec;

final class ProviderStreamingParityTest extends TestCase
{
    public function testOpenAIStreamsChatCompletionsAndSendsRicherConfig(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, ["Content-Type" => "text/event-stream"], $this->sse([
                ["data" => ["choices" => [["delta" => ["role" => "assistant"], "index" => 0]]]],
                ["data" => ["choices" => [["delta" => ["content" => "hel"], "index" => 0]]]],
                ["data" => ["choices" => [["delta" => ["content" => "lo"], "finish_reason" => "stop", "index" => 0]], "usage" => ["prompt_tokens" => 3, "completion_tokens" => 4]]],
                ["data" => "[DONE]"],
            ])),
        ], $history);

        $model = new OpenAIModel(
            apiKey: "openai-key",
            client: $client,
            additionalConfig: [
                "serviceTier" => "priority",
                "strictTools" => true,
                "additionalRequestFields" => ["seed" => 1234],
            ],
        );
        $stream = $model->streamAggregated(
            [Message::user("hi")],
            new StreamOptions(toolSpecs: [new ToolSpec(
                "lookup",
                "Searches.",
                [
                    "type" => "object",
                    "properties" => ["q" => ["type" => "string"]],
                ],
            )]),
        );
        iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertSame("hello", $result->message->text());
        self::assertSame(7, $result->metadata?->usage?->totalTokens());

        $requestBody = $this->requestJson($history[0]);
        self::assertTrue($requestBody["stream"]);
        self::assertSame("priority", $requestBody["service_tier"]);
        self::assertSame(1234, $requestBody["seed"]);
        self::assertTrue($requestBody["tools"][0]["function"]["strict"]);
        self::assertFalse(
            $requestBody["tools"][0]["function"]["parameters"]["additionalProperties"],
        );
    }

    public function testOpenAICompatibleModelUsesSameStreamingParser(): void
    {
        $client = $this->mockClient([
            new Response(200, ["Content-Type" => "text/event-stream"], $this->sse([
                ["data" => ["choices" => [["delta" => ["role" => "assistant"], "index" => 0]]]],
                ["data" => ["choices" => [["delta" => ["content" => "compatible"], "finish_reason" => "stop", "index" => 0]]]],
                ["data" => "[DONE]"],
            ])),
        ]);

        $model = new OpenAICompatibleModel(
            "compat-model",
            "https://compatible.test",
            client: $client,
        );
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        self::assertSame("compatible", $stream->getReturn()->message->text());
    }

    public function testOpenAIResponsesStreamsAndPersistsResponseId(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, ["Content-Type" => "text/event-stream"], $this->sse([
                ["event" => "response.created", "data" => ["type" => "response.created", "response" => ["id" => "resp_stream"]]],
                ["event" => "response.output_text.delta", "data" => ["type" => "response.output_text.delta", "delta" => "res"]],
                ["event" => "response.output_text.delta", "data" => ["type" => "response.output_text.delta", "delta" => "ponse"]],
                ["event" => "response.output_text.done", "data" => ["type" => "response.output_text.done"]],
                ["event" => "response.completed", "data" => ["type" => "response.completed", "response" => ["id" => "resp_stream", "usage" => ["input_tokens" => 2, "output_tokens" => 3]]]],
            ])),
        ], $history);
        $state = new StateStore();
        $model = new OpenAIResponsesModel(apiKey: "openai-key", client: $client, additionalConfig: ["stateful" => true]);

        $stream = $model->streamAggregated(
            [Message::user("hi")],
            new StreamOptions(modelState: $state),
        );
        iterator_to_array($stream, false);

        self::assertSame("response", $stream->getReturn()->message->text());
        self::assertSame("resp_stream", $state->get("response_id"));
        self::assertSame(5, $stream->getReturn()->metadata?->usage?->totalTokens());
        self::assertTrue($this->requestJson($history[0])["stream"]);
    }

    public function testAnthropicStreamsTextAndToolUse(): void
    {
        $client = $this->mockClient([
            new Response(200, ["Content-Type" => "text/event-stream"], $this->sse([
                ["event" => "message_start", "data" => ["type" => "message_start", "message" => ["usage" => ["input_tokens" => 1]]]],
                ["event" => "content_block_start", "data" => ["type" => "content_block_start", "content_block" => ["type" => "text"]]],
                ["event" => "content_block_delta", "data" => ["type" => "content_block_delta", "delta" => ["type" => "text_delta", "text" => "anthropic "]]],
                ["event" => "content_block_stop", "data" => ["type" => "content_block_stop"]],
                ["event" => "content_block_start", "data" => ["type" => "content_block_start", "content_block" => ["type" => "tool_use", "id" => "toolu_1", "name" => "weather"]]],
                ["event" => "content_block_delta", "data" => ["type" => "content_block_delta", "delta" => ["type" => "input_json_delta", "partial_json" => "{\"city\":\"Paris\"}"]]],
                ["event" => "content_block_stop", "data" => ["type" => "content_block_stop"]],
                ["event" => "message_delta", "data" => ["type" => "message_delta", "delta" => ["stop_reason" => "tool_use"], "usage" => ["output_tokens" => 2]]],
                ["event" => "message_stop", "data" => ["type" => "message_stop"]],
            ])),
        ]);

        $model = new AnthropicModel(apiKey: "anthropic-key", client: $client);
        $stream = $model->streamAggregated([Message::user("weather")]);
        iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertSame(StopReason::ToolUse, $result->stopReason);
        self::assertSame("anthropic ", $result->message->text());
        self::assertSame("weather", $result->message->toolUses()[0]->name);
        self::assertSame(["city" => "Paris"], $result->message->toolUses()[0]->input);
        self::assertSame(3, $result->metadata?->usage?->totalTokens());
    }

    public function testGeminiStreamsServerSentEvents(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, ["Content-Type" => "text/event-stream"], $this->sse([
                ["data" => ["candidates" => [["content" => ["parts" => [["text" => "gem"]]]]]]],
                ["data" => ["candidates" => [["content" => ["parts" => [["text" => "ini"]]], "finishReason" => "STOP"]], "usageMetadata" => ["promptTokenCount" => 4, "candidatesTokenCount" => 5]]],
            ])),
        ], $history);

        $model = new GeminiModel(apiKey: "google-key", client: $client);
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        self::assertSame("gemini", $stream->getReturn()->message->text());
        self::assertSame(9, $stream->getReturn()->metadata?->usage?->totalTokens());
        self::assertStringContainsString(
            "streamGenerateContent",
            (string) $history[0]["request"]->getUri(),
        );
        self::assertStringContainsString(
            "alt=sse",
            (string) $history[0]["request"]->getUri(),
        );
    }

    public function testBedrockStreamsEventPayloadsAndSendsConfigSurface(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, ["Content-Type" => "application/vnd.amazon.eventstream"], $this->jsonLines([
                ["messageStart" => ["role" => "assistant"]],
                ["contentBlockStart" => ["contentBlockIndex" => 0, "start" => []]],
                ["contentBlockDelta" => ["contentBlockIndex" => 0, "delta" => ["text" => "bed"]]],
                ["contentBlockDelta" => ["contentBlockIndex" => 0, "delta" => ["text" => "rock"]]],
                ["contentBlockStop" => ["contentBlockIndex" => 0]],
                ["messageStop" => ["stopReason" => "end_turn"]],
                ["metadata" => ["usage" => ["inputTokens" => 6, "outputTokens" => 7], "metrics" => ["latencyMs" => 8]]],
            ])),
        ], $history);

        $model = new BedrockModel(
            modelId: "anthropic.claude-test",
            region: "us-west-2",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $client,
            additionalConfig: [
                "serviceTier" => "priority",
                "strictTools" => true,
                "cacheConfig" => new CacheConfig(),
                "cacheTools" => "default",
                "guardrailId" => "guardrail-1",
                "guardrailVersion" => "1",
                "guardrailStreamProcessingMode" => "sync",
                "additionalRequestFields" => ["thinking" => ["type" => "disabled"]],
                "additionalResponseFieldPaths" => ["trace.guardrail"],
            ],
        );
        $stream = $model->streamAggregated(
            [Message::user("hi")],
            new StreamOptions(
                systemPrompt: "system",
                toolSpecs: [new ToolSpec("lookup", "Searches.")],
            ),
        );
        iterator_to_array($stream, false);

        self::assertSame("bedrock", $stream->getReturn()->message->text());
        self::assertSame(13, $stream->getReturn()->metadata?->usage?->totalTokens());

        $requestBody = $this->requestJson($history[0]);
        self::assertSame("priority", $requestBody["serviceTier"]["type"]);
        self::assertSame("guardrail-1", $requestBody["guardrailConfig"]["guardrailIdentifier"]);
        self::assertSame("sync", $requestBody["guardrailConfig"]["streamProcessingMode"]);
        self::assertSame(["trace.guardrail"], $requestBody["additionalModelResponseFieldPaths"]);
        self::assertSame(["type" => "disabled"], $requestBody["additionalModelRequestFields"]["thinking"]);
        self::assertTrue($requestBody["toolConfig"]["tools"][0]["toolSpec"]["strict"]);
        self::assertFalse(
            $requestBody["toolConfig"]["tools"][0]["toolSpec"]["inputSchema"]["json"]["additionalProperties"],
        );
        self::assertSame("default", $requestBody["system"][1]["cachePoint"]["type"]);
    }

    public function testOllamaStreamsJsonLines(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, [], $this->jsonLines([
                ["message" => ["role" => "assistant", "content" => "ol"], "done" => false],
                ["message" => ["role" => "assistant", "content" => "lama"], "done" => true, "prompt_eval_count" => 2, "eval_count" => 3],
            ])),
        ], $history);

        $model = new OllamaModel(client: $client, additionalConfig: ["temperature" => 0.1]);
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        self::assertSame("ollama", $stream->getReturn()->message->text());
        self::assertSame(5, $stream->getReturn()->metadata?->usage?->totalTokens());
        $requestBody = $this->requestJson($history[0]);
        self::assertTrue($requestBody["stream"]);
        self::assertSame(0.1, $requestBody["options"]["temperature"]);
    }

    public function testSageMakerStreamsOpenAICompatibleJsonLines(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, [], $this->jsonLines([
                ["choices" => [["delta" => ["content" => "sage"], "index" => 0]]],
                ["choices" => [["delta" => ["content" => "maker"], "finish_reason" => "stop", "index" => 0]], "usage" => ["prompt_tokens" => 1, "completion_tokens" => 2]],
            ])),
        ], $history);

        $model = new SageMakerModel(
            endpointName: "endpoint",
            region: "us-east-1",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $client,
            additionalConfig: [
                "targetModel" => "model.tar.gz",
                "serviceTier" => "priority",
            ],
        );
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);

        self::assertSame("sagemaker", $stream->getReturn()->message->text());
        self::assertStringContainsString(
            "/invocations-response-stream",
            $history[0]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "model.tar.gz",
            $history[0]["request"]->getHeaderLine("x-amzn-sagemaker-target-model"),
        );
        self::assertSame("priority", $this->requestJson($history[0])["service_tier"]);
    }

    public function testNativeTokenCountingRequiresOptInAndFallsBackOnProviderError(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, [], '{"input_tokens":42}'), new Response(400),
            new Response(200, [], '{"totalTokens":7}'), new Response(400),
            new Response(200, [], '{"inputTokens":9}'), new Response(400),
            new Response(200, [], '{"input_tokens":13}'), new Response(400),
            new Response(200, [], '{"tokens":[11,22,33]}'), new Response(400),
        ], $history);
        $models = [
            [new AnthropicModel(apiKey: 'anthropic-key', client: $client), '/v1/messages/count_tokens', 42],
            [new GeminiModel(apiKey: 'google-key', client: $client), '/v1beta/models/gemini-2.5-flash:countTokens', 7],
            [new BedrockModel('anthropic.claude-test', region: 'us-west-2', client: $client, apiKey: 'test-key'), '/model/anthropic.claude-test/count-tokens', 9],
            [new OpenAIResponsesModel(client: $client), '/v1/responses/input_tokens', 13],
            [new LlamaCppModel(client: $client), '/tokenize', 3],
        ];
        $messages = [Message::user('Count input tokens.')];
        foreach ($models as $index => [$model, $path, $count]) {
            $estimated = $model->countTokens($messages);
            self::assertGreaterThan(0, $estimated);
            self::assertCount($index * 2, $history);

            $model->updateConfig(['use_native_token_count' => true]);
            self::assertSame($count, $model->countTokens($messages));
            self::assertSame($estimated, $model->countTokens($messages));
            self::assertSame($path, $history[$index * 2]['request']->getUri()->getPath());

            $model->updateConfig(['use_native_token_count' => false]);
            self::assertSame($estimated, $model->countTokens($messages));
        }
        self::assertCount(10, $history);
        self::assertSame(['model', 'messages'], array_keys($this->requestJson($history[0])));
        self::assertSame(['messages'], array_keys($this->requestJson($history[4])['input']['converse']));
        self::assertSame(['model', 'input'], array_keys($this->requestJson($history[6])));
        self::assertSame(['messages'], array_keys($this->requestJson($history[8])));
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

    /**
     * @param list<array{event?: string, data: array<string, mixed>|string}> $frames
     */
    private function sse(array $frames): string
    {
        $encoded = "";
        foreach ($frames as $frame) {
            if (isset($frame["event"])) {
                $encoded .= "event: " . $frame["event"] . "\n";
            }
            $data = $frame["data"];
            $encoded .= "data: " . (is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR)) . "\n\n";
        }

        return $encoded;
    }

    /** @param list<array<string, mixed>> $events */
    private function jsonLines(array $events): string
    {
        return implode(
            "\n",
            array_map(
                static fn(array $event): string => json_encode($event, JSON_THROW_ON_ERROR),
                $events,
            ),
        );
    }

    /**
     * @param array<string, mixed> $historyEntry
     * @return array<string, mixed>
     */
    private function requestJson(array $historyEntry): array
    {
        $decoded = json_decode(
            (string) $historyEntry["request"]->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($decoded);

        return $decoded;
    }
}
