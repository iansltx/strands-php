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
use Strands\Models\BedrockModel;
use Strands\Models\CacheConfig;
use Strands\Models\StreamOptions;
use Strands\Tools\ToolSpec;

final class BedrockPromptCachingParityTest extends TestCase
{
    public function testAutoInjectedCachePointsIncludeTargetTtls(): void
    {
        $history = [];
        $model = $this->bedrockModel($history, [
            "cacheConfig" => new CacheConfig(
                ttl: "1h",
                toolsTtl: "1h",
                messagesTtl: "5m",
            ),
            "cacheTools" => "default",
        ]);

        $stream = $model->streamAggregated(
            [Message::user("hi")],
            new StreamOptions(
                systemPrompt: "system",
                toolSpecs: [new ToolSpec("lookup", "Searches.")],
            ),
        );
        iterator_to_array($stream, false);

        $requestBody = $this->requestJson($history[0]);

        self::assertSame(
            ["type" => "default", "ttl" => "1h"],
            $requestBody["toolConfig"]["tools"][1]["cachePoint"],
        );
        self::assertSame(
            ["type" => "default", "ttl" => "1h"],
            $requestBody["toolConfig"]["tools"][2]["cachePoint"],
        );
        self::assertSame(
            ["type" => "default", "ttl" => "5m"],
            $requestBody["system"][1]["cachePoint"],
        );
        self::assertSame(
            ["type" => "default", "ttl" => "5m"],
            $requestBody["messages"][0]["content"][1]["cachePoint"],
        );
    }

    public function testAutoInjectedCachePointsOmitTtlWhenUnset(): void
    {
        $history = [];
        $model = $this->bedrockModel($history, [
            "cacheConfig" => new CacheConfig(),
            "cacheTools" => "default",
        ]);

        $stream = $model->streamAggregated(
            [Message::user("hi")],
            new StreamOptions(
                systemPrompt: "system",
                toolSpecs: [new ToolSpec("lookup", "Searches.")],
            ),
        );
        iterator_to_array($stream, false);

        $requestBody = $this->requestJson($history[0]);

        self::assertSame(
            ["type" => "default"],
            $requestBody["toolConfig"]["tools"][1]["cachePoint"],
        );
        self::assertSame(
            ["type" => "default"],
            $requestBody["toolConfig"]["tools"][2]["cachePoint"],
        );
        self::assertSame(
            ["type" => "default"],
            $requestBody["system"][1]["cachePoint"],
        );
        self::assertSame(
            ["type" => "default"],
            $requestBody["messages"][0]["content"][1]["cachePoint"],
        );
    }

    public function testCacheConfigAcceptsArrayTtlAliases(): void
    {
        $config = CacheConfig::from([
            "strategy" => "anthropic",
            "type" => "default",
            "ttl" => "1h",
            "toolsTTL" => "1h",
            "messages_ttl" => "5m",
        ]);

        self::assertInstanceOf(CacheConfig::class, $config);
        self::assertSame("1h", $config->ttl);
        self::assertSame("1h", $config->ttlForTools());
        self::assertSame("5m", $config->ttlForMessages());
        self::assertSame(
            ["cachePoint" => ["type" => "default", "ttl" => "5m"]],
            $config->toBedrockCachePoint($config->ttlForMessages()),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @param array<string, mixed> $additionalConfig
     */
    private function bedrockModel(
        array &$history,
        array $additionalConfig,
    ): BedrockModel {
        return new BedrockModel(
            modelId: "anthropic.claude-test",
            region: "us-west-2",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $this->mockClient($history),
            additionalConfig: $additionalConfig,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private function mockClient(array &$history): Client
    {
        $mock = new MockHandler([
            new Response(
                200,
                [],
                json_encode(
                    [
                        "output" => [
                            "message" => [
                                "content" => [["text" => "ok"]],
                            ],
                        ],
                        "stopReason" => "end_turn",
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(
            Middleware::mapRequest(function (
                \Psr\Http\Message\RequestInterface $request,
            ) use (&$history): \Psr\Http\Message\RequestInterface {
                $history[] = ["request" => $request];

                return $request;
            }),
        );

        return new Client([
            "handler" => $stack,
            "base_uri" => "https://bedrock-runtime.us-west-2.amazonaws.com",
        ]);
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
