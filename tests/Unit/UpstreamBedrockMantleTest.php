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
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Messages\Message;
use Strands\Models\BedrockMantle;
use Strands\Models\BedrockMantleConfig;
use Strands\Models\LlamaApiModel;
use Strands\Models\OpenAICompatibleModel;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Support\Json;

final class UpstreamBedrockMantleTest extends TestCase
{
    public function testModelPrefixesSelectTheMantleBasePath(): void
    {
        $openaiPath = [
            "openai.gpt-5.6-luna",
            "openai.gpt-6-turbo",
            "xai.grok-4.1",
            "google.gemma-4-e4b",
        ];
        foreach ($openaiPath as $modelId) {
            self::assertSame(
                "/openai/v1",
                BedrockMantle::basePath($modelId, "bedrock-mantle"),
            );
        }

        foreach (
            ["openai.gpt-oss-120b", "google.gemma-3-27b", "gpt-5.4"] as $modelId
        ) {
            self::assertSame(
                "/v1",
                BedrockMantle::basePath($modelId, "bedrock-mantle"),
            );
        }

        self::assertSame(
            "/openai/v1",
            BedrockMantle::basePath("openai.gpt-oss-120b", "bedrock-runtime"),
        );
        self::assertSame(
            "https://bedrock-mantle.us-west-2.api.aws",
            BedrockMantle::origin("us-west-2", "bedrock-mantle"),
        );
        self::assertSame(
            "https://bedrock-runtime.eu-west-1.amazonaws.com",
            BedrockMantle::origin("eu-west-1", "bedrock-runtime"),
        );
    }

    public function testMalformedRegionsAndUnknownEndpointsAreRejected(): void
    {
        foreach (["us-east-1\n", "US-EAST-1", "east-1"] as $region) {
            try {
                BedrockMantle::origin($region, "bedrock-mantle");
                self::fail("Region {$region} should have been rejected.");
            } catch (ConfigurationException $exception) {
                self::assertStringContainsString(
                    "Invalid AWS region",
                    $exception->getMessage(),
                );
            }
        }

        $this->expectException(ConfigurationException::class);
        BedrockMantle::basePath("gpt-5.4", "bedrock-other");
    }

    public function testRegionFallsBackToTheEnvironment(): void
    {
        $region = getenv("AWS_REGION");
        $default = getenv("AWS_DEFAULT_REGION");
        putenv("AWS_REGION");
        putenv("AWS_DEFAULT_REGION=eu-west-1");
        try {
            self::assertSame(
                "eu-west-1",
                BedrockMantle::region(new BedrockMantleConfig()),
            );
        } finally {
            $this->restoreEnv("AWS_REGION", $region);
            $this->restoreEnv("AWS_DEFAULT_REGION", $default);
        }
    }

    public function testChatAndResponsesRequestsUseTheResolvedMantlePath(): void
    {
        $history = [];
        $mantle = new BedrockMantleConfig(
            region: "us-west-2",
            bearerToken: "mantle-token",
        );
        $chat = new OpenAIModel(
            modelId: "openai.gpt-5.6-luna",
            client: $this->mockClient($history),
            additionalConfig: ["streaming" => false],
            bedrockMantle: $mantle,
        );
        iterator_to_array($chat->streamAggregated([Message::user("hi")]), false);
        $request = $this->request($history[0]);
        self::assertSame("/openai/v1/chat/completions", $request->getUri()->getPath());
        self::assertSame("Bearer mantle-token", $request->getHeaderLine("authorization"));
        self::assertSame(
            "openai.gpt-5.6-luna",
            Json::decodeObject((string) $request->getBody())["model"],
        );

        $history = [];
        $oss = new OpenAIModel(
            modelId: "openai.gpt-oss-120b",
            client: $this->mockClient($history),
            additionalConfig: ["streaming" => false],
            bedrockMantle: new BedrockMantleConfig(
                region: "us-east-1",
                endpoint: "bedrock-runtime",
                bearerToken: "runtime-token",
            ),
        );
        iterator_to_array($oss->streamAggregated([Message::user("hi")]), false);
        self::assertSame(
            "/openai/v1/chat/completions",
            $this->request($history[0])->getUri()->getPath(),
        );

        $history = [];
        $responses = new OpenAIResponsesModel(
            modelId: "google.gemma-3-27b",
            client: $this->mockClient($history),
            additionalConfig: ["streaming" => false],
            bedrockMantle: $mantle,
        );
        iterator_to_array(
            $responses->streamAggregated([Message::user("hi")]),
            false,
        );
        $request = $this->request($history[0]);
        self::assertSame("/v1/responses", $request->getUri()->getPath());
        self::assertSame("Bearer mantle-token", $request->getHeaderLine("authorization"));
    }

    public function testMantleRejectsAnExplicitOpenAiKeyAndIgnoresTheEnvironment(): void
    {
        $previous = getenv("OPENAI_API_KEY");
        putenv("OPENAI_API_KEY=env-key");
        try {
            $history = [];
            $model = new OpenAIModel(
                client: $this->mockClient($history),
                additionalConfig: ["streaming" => false],
                bedrockMantle: new BedrockMantleConfig(
                    region: "us-east-1",
                    bearerToken: "mantle-token",
                ),
            );
            iterator_to_array($model->streamAggregated([Message::user("hi")]), false);
            self::assertSame(
                "Bearer mantle-token",
                $this->request($history[0])->getHeaderLine("authorization"),
            );

            $this->expectException(ConfigurationException::class);
            new OpenAIModel(
                apiKey: "explicit",
                bedrockMantle: new BedrockMantleConfig(region: "us-east-1"),
            );
        } finally {
            $this->restoreEnv("OPENAI_API_KEY", $previous);
        }
    }

    public function testMintedBearerTokenMatchesTheSigV4Presign(): void
    {
        $token = BedrockMantle::mint(
            "AKIAEXAMPLE",
            "wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY",
            "us-east-1",
            "session/token+=",
            43200,
            new \DateTimeImmutable("2026-10-03T15:30:00Z"),
        );

        self::assertSame(
            "bedrock-api-key-YmVkcm9jay5hbWF6b25hd3MuY29tLz9BY3Rpb249Q2FsbFdpdGhCZWFyZXJUb2tlbiZYLUFtei1BbGdvcml0aG09QVdTNC1ITUFDLVNIQTI1NiZYLUFtei1DcmVkZW50aWFsPUFLSUFFWEFNUExFJTJGMjAyNjEwMDMlMkZ1cy1lYXN0LTElMkZiZWRyb2NrJTJGYXdzNF9yZXF1ZXN0JlgtQW16LURhdGU9MjAyNjEwMDNUMTUzMDAwWiZYLUFtei1FeHBpcmVzPTQzMjAwJlgtQW16LVNlY3VyaXR5LVRva2VuPXNlc3Npb24lMkZ0b2tlbiUyQiUzRCZYLUFtei1TaWduZWRIZWFkZXJzPWhvc3QmWC1BbXotU2lnbmF0dXJlPWJlMTE2Njg0MDNmYjg2ODQ5ODMxYWZlM2Q3MjM1YThhOTkzMWM2M2FhZjgxZTMxMzgwODk1NWNmMTA4ZDkxM2MmVmVyc2lvbj0x",
            $token,
        );
    }

    public function testMantleAndVllmOverflowPhrasesAreContextErrors(): void
    {
        $caught = 0;
        foreach (
            [
                "Request exceeds model maximum.",
                "Input exceeds the max_model_len.",
            ] as $message
        ) {
            $history = [];
            $model = new OpenAICompatibleModel(
                "compat-model",
                "https://example.test",
                client: $this->mockClient($history, Json::encode([
                    "error" => ["message" => $message],
                ]), 400),
                additionalConfig: ["streaming" => false],
            );
            try {
                iterator_to_array($model->streamAggregated([Message::user("hi")]), false);
                self::fail("Expected context overflow for {$message}");
            } catch (ContextWindowOverflowError) {
                $caught++;
            }
        }

        self::assertSame(2, $caught);
    }

    public function testLlamaApiRemainsConstructable(): void
    {
        $history = [];
        $model = new LlamaApiModel(
            apiKey: "llama-key",
            client: $this->mockClient($history),
            additionalConfig: ["streaming" => false],
        );
        $result = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($result, false);
        self::assertSame("ok", $result->getReturn()->message->text());
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private function mockClient(
        array &$history,
        string $body = "",
        int $status = 200,
    ): Client {
        if ($body === "") {
            $body = Json::encode([
                "choices" => [[
                    "message" => ["role" => "assistant", "content" => "ok"],
                    "finish_reason" => "stop",
                ]],
                "output" => [[
                    "type" => "message",
                    "content" => [["type" => "output_text", "text" => "ok"]],
                ]],
            ]);
        }
        $stack = HandlerStack::create(new MockHandler([
            new Response($status, [], $body),
        ]));
        $stack->push(
            Middleware::mapRequest(function (
                RequestInterface $request,
            ) use (&$history): RequestInterface {
                $history[] = ["request" => $request];

                return $request;
            }),
        );

        return new Client(["handler" => $stack, "http_errors" => true]);
    }

    /** @param array<string, mixed> $entry */
    private function request(array $entry): RequestInterface
    {
        $request = $entry["request"];
        self::assertInstanceOf(RequestInterface::class, $request);

        return $request;
    }

    private function restoreEnv(string $name, string|false $previous): void
    {
        if ($previous === false) {
            putenv($name);

            return;
        }

        putenv($name . "=" . $previous);
    }
}
