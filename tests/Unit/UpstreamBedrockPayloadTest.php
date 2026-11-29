<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\AudioBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\GuardContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\S3Location;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Models\BedrockModel;
use Strands\Models\GuardrailConfig;
use Strands\Support\Json;

final class UpstreamBedrockPayloadTest extends TestCase
{
    public function testMalformedRegionsAreRejectedBeforeAClientIsUsed(): void
    {
        foreach (
            [
                "x@attacker.com:443/#",
                "us-east-1\n",
                "us-east-1/",
                "US-EAST-1",
                "east-1",
            ] as $region
        ) {
            try {
                new BedrockModel(
                    region: $region,
                    accessKeyId: "AKIAEXAMPLE",
                    secretAccessKey: "secret",
                );
                self::fail("Region {$region} should have been rejected.");
            } catch (ConfigurationException $exception) {
                self::assertStringContainsString(
                    "Invalid AWS region",
                    $exception->getMessage(),
                );
            }
        }
    }

    public function testWellFormedRegionsFormatRequests(): void
    {
        foreach (
            ["us-east-1", "ap-southeast-1", "us-gov-east-1", "eu-central-1"] as $region
        ) {
            $model = new BedrockModel(
                region: $region,
                accessKeyId: "AKIAEXAMPLE",
                secretAccessKey: "secret",
            );

            self::assertSame(
                [
                    [
                        "role" => "user",
                        "content" => [["text" => "hi"]],
                    ],
                ],
                $model->formatRequest([Message::user("hi")])["messages"],
            );
        }
    }

    public function testApiKeyUsesBearerAuthentication(): void
    {
        $history = [];
        $model = $this->streamingModel($history, apiKey: "br-test-key");
        iterator_to_array($model->stream([Message::user("hi")]));

        self::assertSame(
            "Bearer br-test-key",
            $history[0]["request"]->getHeaderLine("authorization"),
        );
    }

    public function testBearerTokenEnvironmentVariableIsUsedWhenConstructorOmitsTheKey(): void
    {
        $history = [];
        $this->withEnv(
            [
                "AWS_BEARER_TOKEN_BEDROCK" => "br-from-env",
                "AWS_ACCESS_KEY_ID" => null,
                "AWS_SECRET_ACCESS_KEY" => null,
            ],
            function () use (&$history): void {
                $model = new BedrockModel(
                    region: "us-west-2",
                    client: $this->mockClient($history),
                );
                iterator_to_array($model->stream([Message::user("hi")]));
            },
        );

        self::assertSame(
            "Bearer br-from-env",
            $history[0]["request"]->getHeaderLine("authorization"),
        );
    }

    public function testConstructorApiKeyOverridesTheEnvironmentVariable(): void
    {
        $history = [];
        $this->withEnv(
            ["AWS_BEARER_TOKEN_BEDROCK" => "br-from-env"],
            function () use (&$history): void {
                $model = $this->streamingModel($history, apiKey: "br-explicit");
                iterator_to_array($model->stream([Message::user("hi")]));
            },
        );

        self::assertSame(
            "Bearer br-explicit",
            $history[0]["request"]->getHeaderLine("authorization"),
        );
    }

    public function testEmptyConstructorApiKeyDoesNotReadTheEnvironmentVariable(): void
    {
        $history = [];
        $this->withEnv(
            ["AWS_BEARER_TOKEN_BEDROCK" => "br-from-env"],
            function () use (&$history): void {
                $model = $this->streamingModel($history, apiKey: "");
                iterator_to_array($model->stream([Message::user("hi")]));
            },
        );

        self::assertStringContainsString(
            "AWS4-HMAC-SHA256",
            $history[0]["request"]->getHeaderLine("authorization"),
        );
    }

    public function testMissingCredentialsAreReportedWhenTheFirstRequestIsSigned(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->withEnv(
            [
                "AWS_ACCESS_KEY_ID" => null,
                "AWS_SECRET_ACCESS_KEY" => null,
                "AWS_BEARER_TOKEN_BEDROCK" => null,
                "AWS_SESSION_TOKEN" => null,
                "AWS_PROFILE" => "strands-missing-test-profile",
                "AWS_CONFIG_FILE" => sys_get_temp_dir() . '/strands-missing-config-' . bin2hex(random_bytes(8)),
                "AWS_SHARED_CREDENTIALS_FILE" => sys_get_temp_dir() . '/strands-missing-credentials-' . bin2hex(random_bytes(8)),
                "AWS_CONTAINER_CREDENTIALS_RELATIVE_URI" => null,
                "AWS_CONTAINER_CREDENTIALS_FULL_URI" => null,
                "AWS_WEB_IDENTITY_TOKEN_FILE" => null,
                "AWS_ROLE_ARN" => null,
                "AWS_EC2_METADATA_DISABLED" => 'true',
            ],
            static function (): void {
                $client = new Client(['handler' => new MockHandler()]);
                $model = new BedrockModel(region: "us-east-1", client: $client);
                iterator_to_array($model->stream([Message::user('hello')]), false);
            },
        );
    }

    public function testFormatRequestConvertsNativeMediaAndSkipsUnsupportedLocations(): void
    {
        $model = $this->model();
        $request = $model->formatRequest([
            Message::user([
                new AudioBlock("wav", ["bytes" => "audio_data"]),
                new AudioBlock("wav", [
                    "location" => new S3Location(
                        "s3://bucket/audio.wav",
                        "123456789012",
                    ),
                ]),
                new ImageBlock("png", [
                    "location" => ["type" => "s3", "uri" => "s3://bucket/image.png"],
                ]),
                new ImageBlock("gif", ["url" => "https://example.test/a.gif"]),
                new VideoBlock("3gp", ["bytes" => "video_data"]),
                new DocumentBlock("notes.pdf", "pdf", ["bytes" => "pdf_data"]),
                new TextBlock("caption"),
            ]),
        ]);
        $content = $request["messages"][0]["content"];

        self::assertSame(
            [
                "audio" => [
                    "format" => "wav",
                    "source" => ["bytes" => base64_encode("audio_data")],
                ],
            ],
            $content[0],
        );
        self::assertSame(
            [
                "s3Location" => [
                    "uri" => "s3://bucket/audio.wav",
                    "bucketOwner" => "123456789012",
                ],
            ],
            $content[1]["audio"]["source"],
        );
        self::assertSame(
            ["s3Location" => ["uri" => "s3://bucket/image.png"]],
            $content[2]["image"]["source"],
        );
        self::assertSame(
            [
                "video" => [
                    "format" => "three_gp",
                    "source" => ["bytes" => base64_encode("video_data")],
                ],
            ],
            $content[3],
        );
        self::assertSame(
            [
                "document" => [
                    "name" => "notes.pdf",
                    "format" => "pdf",
                    "source" => ["bytes" => base64_encode("pdf_data")],
                ],
            ],
            $content[4],
        );
        self::assertSame(["text" => "caption"], $content[5]);
        self::assertCount(6, $content);
    }

    public function testVideoFormatAliasesNormalizeToThreeGp(): void
    {
        $model = $this->model();
        foreach (["3gp", "3g2", "3gpp"] as $format) {
            $request = $model->formatRequest([
                Message::user([new VideoBlock($format, ["bytes" => "v"])]),
            ]);

            self::assertSame(
                "three_gp",
                $request["messages"][0]["content"][0]["video"]["format"],
            );
        }
    }

    public function testNovaConvertsToolResultJsonAndOmitsStatus(): void
    {
        $nested = [
            "results" => [["id" => 1, "data" => ["nested" => true]]],
            "metadata" => ["total" => 1],
        ];
        $model = $this->model("us.amazon.nova-pro-v1:0");
        $request = $model->formatRequest([
            Message::user([
                new ToolResultBlock("tool123", "success", [
                    new TextBlock("Some text output"),
                    new JsonBlock($nested),
                ]),
            ]),
        ]);
        $toolResult = $request["messages"][0]["content"][0]["toolResult"];

        self::assertArrayNotHasKey("status", $toolResult);
        self::assertSame(
            ["text" => "Some text output"],
            $toolResult["content"][0],
        );
        self::assertSame(
            $nested,
            Json::decodeObject($toolResult["content"][1]["text"]),
        );
    }

    public function testClaudePreservesToolResultJsonAndStatus(): void
    {
        $model = $this->model("us.anthropic.claude-sonnet-4-20250514-v1:0");
        $request = $model->formatRequest([
            Message::user([
                new ToolResultBlock("tool789", "error", [
                    new JsonBlock(["key" => "value"]),
                ]),
            ]),
        ]);
        $toolResult = $request["messages"][0]["content"][0]["toolResult"];

        self::assertSame("error", $toolResult["status"]);
        self::assertSame(["json" => ["key" => "value"]], $toolResult["content"][0]);
    }

    public function testToolInputsAndEmptyToolResultsAreNormalized(): void
    {
        $model = $this->model("amazon.titan-text-v1");
        $request = $model->formatRequest([
            Message::assistant([
                new ToolUseBlock("run_query", "tool_001", ["value"]),
                new ToolUseBlock("run_query", "tool_002", ["sql" => "SELECT 1"]),
                new ToolUseBlock("run_query", "tool_003", "invalid"),
            ]),
            Message::user([
                new ToolResultBlock("tool_001", "success", []),
            ]),
        ]);

        self::assertSame(
            "{}",
            Json::encode($request["messages"][0]["content"][0]["toolUse"]["input"]),
        );
        self::assertSame(
            ["sql" => "SELECT 1"],
            $request["messages"][0]["content"][1]["toolUse"]["input"],
        );
        self::assertSame(
            "{}",
            Json::encode($request["messages"][0]["content"][2]["toolUse"]["input"]),
        );
        self::assertSame(
            [["text" => ""]],
            $request["messages"][1]["content"][0]["toolResult"]["content"],
        );
        self::assertArrayNotHasKey(
            "status",
            $request["messages"][1]["content"][0]["toolResult"],
        );
    }

    public function testExplicitToolResultStatusOverride(): void
    {
        $model = $this->model("amazon.nova-lite-v1:0", [
            "includeToolResultStatus" => true,
        ]);
        $request = $model->formatRequest([
            Message::user([
                new ToolResultBlock("tool123", "success", [new TextBlock("ok")]),
            ]),
        ]);

        self::assertSame(
            "success",
            $request["messages"][0]["content"][0]["toolResult"]["status"],
        );
    }

    public function testGuardContentQualifiersAreOptional(): void
    {
        $model = $this->model();
        $request = $model->formatRequest([
            Message::user([
                new GuardContentBlock(text: ["text" => "evaluate me"]),
                new GuardContentBlock(
                    text: [
                        "text" => "evaluate me",
                        "qualifiers" => ["guard_content"],
                    ],
                ),
            ]),
        ]);

        self::assertSame(
            ["guardContent" => ["text" => ["text" => "evaluate me"]]],
            $request["messages"][0]["content"][0],
        );
        self::assertSame(
            [
                "guardContent" => [
                    "text" => [
                        "text" => "evaluate me",
                        "qualifiers" => ["guard_content"],
                    ],
                ],
            ],
            $request["messages"][0]["content"][1],
        );
    }

    public function testPartialGuardrailConfigurationIsRejectedAtConstruction(): void
    {
        $cases = [
            ['guardrail_id' => 'example'],
            ['guardrailVersion' => 'DRAFT'],
            ['guardrailId' => '', 'guardrail_version' => '1'],
            ['guardrail_id' => 'example', 'guardrail_version' => ''],
            ['guardrailConfig' => ['guardrailIdentifier' => 'example']],
            ['guardrail_config' => ['identifier' => 'example', 'version' => '']],
        ];
        foreach ($cases as $config) {
            try {
                $this->model(config: $config);
                self::fail('A partial guardrail configuration was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('guardrail', $error->getMessage());
                self::assertStringContainsString('version', $error->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        new GuardrailConfig('', 'DRAFT');
    }

    public function testGuardrailUpdatesValidateTheMergedPairBeforeChangingTheRequest(): void
    {
        $model = $this->model(config: ['guardrail_id' => 'example', 'guardrailVersion' => 'DRAFT']);
        $messages = [Message::user('hello')];
        $model->updateConfig(['guardrailVersion' => '1', 'guardrail_trace' => 'disabled']);

        try {
            $model->updateConfig(['guardrailId' => null, 'guardrail_trace' => 'enabled']);
            self::fail('A guardrail update removed the identifier without removing the version.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('must be set together', $error->getMessage());
        }
        self::assertSame([
            'guardrailIdentifier' => 'example', 'guardrailVersion' => '1', 'trace' => 'disabled',
        ], $model->formatRequest($messages)['guardrailConfig']);
        $model->updateConfig(['guardrailId' => null, 'guardrailVersion' => '']);
        self::assertArrayNotHasKey('guardrailConfig', $model->formatRequest($messages));
    }

    public function testLatestUserMessageWrapsSupportedGuardrailContent(): void
    {
        $model = $this->model(config: ["guardrailLatestMessage" => true]);
        $request = $model->formatRequest([
            Message::user("First message"),
            Message::assistant("First response"),
            Message::user([
                new TextBlock("Look at this image"),
                new ImageBlock("png", ["bytes" => "png"]),
                new ImageBlock("gif", ["bytes" => "gif"]),
            ]),
            Message::assistant([
                new ToolUseBlock("knowledge_base", "tool-1", ["query" => "tax"]),
            ]),
            Message::user([
                new ToolResultBlock("tool-1", "success", [
                    new TextBlock("The standard deduction is $14,600."),
                ]),
            ]),
        ]);
        $messages = $request["messages"];

        self::assertSame(
            ["text" => "First message"],
            $messages[0]["content"][0],
        );
        self::assertSame(
            [
                "guardContent" => ["text" => ["text" => "Look at this image"]],
            ],
            $messages[2]["content"][0],
        );
        self::assertSame(
            "png",
            $messages[2]["content"][1]["guardContent"]["image"]["format"],
        );
        self::assertSame(
            ["bytes" => base64_encode("png")],
            $messages[2]["content"][1]["guardContent"]["image"]["source"],
        );
        self::assertSame("gif", $messages[2]["content"][2]["image"]["format"]);
        self::assertArrayNotHasKey("guardContent", $messages[2]["content"][2]);
        self::assertArrayHasKey("toolResult", $messages[4]["content"][0]);
        self::assertArrayNotHasKey("guardContent", $messages[4]["content"][0]);
    }

    public function testSignatureOnlyReasoningIsPreservedAndDeepseekDropsIt(): void
    {
        $model = $this->model();
        $request = $model->formatRequest([
            Message::assistant([
                new ReasoningBlock(null, "sig-only"),
                new ReasoningBlock(null, null, "redacted"),
                new TextBlock("done"),
            ]),
        ]);
        $content = $request["messages"][0]["content"];

        self::assertSame(
            ["reasoningContent" => ["reasoningText" => ["signature" => "sig-only"]]],
            $content[0],
        );
        self::assertSame(
            ["reasoningContent" => ["redactedContent" => "redacted"]],
            $content[1],
        );

        $deepseek = $this->model("us.deepseek.r1-v1:0");
        $filtered = $deepseek->formatRequest([
            Message::user("Hello"),
            Message::assistant([
                new ReasoningBlock("Only reasoning"),
            ]),
            Message::user("Follow up"),
        ]);

        self::assertCount(2, $filtered["messages"]);
        self::assertSame(
            [["text" => "Hello"]],
            $filtered["messages"][0]["content"],
        );
        self::assertSame(
            [["text" => "Follow up"]],
            $filtered["messages"][1]["content"],
        );
    }

    public function testNonStreamingReasoningHandlesMissingTextAndRedaction(): void
    {
        $history = [];
        $model = $this->streamingModel($history, body: Json::encode([
            "output" => [
                "message" => [
                    "role" => "assistant",
                    "content" => [
                        ["reasoningContent" => ["reasoningText" => ["signature" => "sig-only"]]],
                        ["reasoningContent" => ["reasoningText" => []]],
                        ["reasoningContent" => ["redactedContent" => "hidden"]],
                        ["text" => "done"],
                    ],
                ],
            ],
            "stopReason" => "end_turn",
            "usage" => ["inputTokens" => 1, "outputTokens" => 2],
        ]));
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream);
        $message = $stream->getReturn()->message;

        self::assertInstanceOf(ReasoningBlock::class, $message->content[0]);
        self::assertNull($message->content[0]->text);
        self::assertSame("sig-only", $message->content[0]->signature);
        self::assertInstanceOf(ReasoningBlock::class, $message->content[1]);
        self::assertSame("hidden", $message->content[1]->redactedContent);
        self::assertSame("done", $message->text());
        self::assertCount(3, $message->content);
    }

    public function testCitationsAreFilteredOnRequestAndAggregatedOnResponse(): void
    {
        $model = $this->model();
        $request = $model->formatRequest([
            Message::assistant(new CitationsBlock(
                [[
                    "title" => "Notes",
                    "location" => ["documentPage" => ["documentIndex" => 0, "start" => 1, "end" => 2]],
                    "sourceContent" => [["text" => "page"], ["ignored" => true]],
                    "extra" => "drop",
                ]],
                [["text" => "cited"]],
            )),
        ]);

        self::assertSame([
            "citationsContent" => [
                "citations" => [[
                    "location" => ["documentPage" => ["documentIndex" => 0, "start" => 1, "end" => 2]],
                    "sourceContent" => [["text" => "page"]],
                    "title" => "Notes",
                ]],
                "content" => [["text" => "cited"]],
            ],
        ], $request["messages"][0]["content"][0]);

        $history = [];
        $streaming = $this->streamingModel($history, body: Json::encode([
            "output" => [
                "message" => [
                    "role" => "assistant",
                    "content" => [[
                        "citationsContent" => [
                            "content" => [["text" => "from bedrock"]],
                            "citations" => [[
                                "title" => "Source",
                                "location" => ["web" => ["url" => "https://example.test"]],
                            ]],
                        ],
                    ]],
                ],
            ],
            "stopReason" => "end_turn",
        ]));
        $stream = $streaming->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        $block = $stream->getReturn()->message->content[0];

        self::assertInstanceOf(CitationsBlock::class, $block);
        self::assertSame("from bedrock", $stream->getReturn()->message->text());
        self::assertSame("Source", $block->citations[0]["title"]);
    }

    public function testStreamingCitationDeltasStayWithTheTextBlock(): void
    {
        $history = [];
        $model = $this->streamingModel($history, body: $this->jsonLines([
            ["contentBlockStart" => ["start" => []]],
            ["contentBlockDelta" => ["delta" => ["text" => "streamed"]]],
            ["contentBlockDelta" => ["delta" => ["citation" => [
                "title" => "Stream",
                "location" => ["documentChar" => ["documentIndex" => 1, "start" => 0, "end" => 3]],
            ]]]],
            ["contentBlockStop" => []],
            ["messageStop" => ["stopReason" => "end_turn"]],
        ]));
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream, false);
        $block = $stream->getReturn()->message->content[0];

        self::assertInstanceOf(CitationsBlock::class, $block);
        self::assertSame("streamed", $stream->getReturn()->message->text());
        self::assertSame("Stream", $block->citations[0]["title"]);
    }

    public function testTraceDisabledGuardrailStopRedactsInput(): void
    {
        $history = [];
        $model = $this->streamingModel($history, body: $this->jsonLines([
            ["contentBlockDelta" => ["delta" => ["text" => "blocked"]]],
            ["contentBlockStop" => []],
            ["messageStop" => ["stopReason" => "guardrail_intervened"]],
            ["metadata" => ["usage" => ["inputTokens" => 1, "outputTokens" => 1]]],
        ]));
        $stream = $model->streamAggregated([Message::user("secret")]);
        iterator_to_array($stream);
        $result = $stream->getReturn();

        self::assertSame(
            ["userMessage" => "[Input blocked by guardrail]"],
            $result->redaction,
        );
        self::assertSame("blocked", $result->message->text());
    }

    public function testAnonymizedGuardrailTraceDoesNotRedact(): void
    {
        $history = [];
        $model = $this->streamingModel($history, body: $this->jsonLines([
            ["contentBlockDelta" => ["delta" => ["text" => "{NAME}"]]],
            ["contentBlockStop" => []],
            ["messageStop" => ["stopReason" => "guardrail_intervened"]],
            [
                "metadata" => [
                    "usage" => ["inputTokens" => 1, "outputTokens" => 1],
                    "trace" => [
                        "guardrail" => [
                            "outputAssessments" => [
                                "guard" => [
                                    [
                                        "sensitiveInformationPolicy" => [
                                            "regexes" => [
                                                [
                                                    "action" => "ANONYMIZED",
                                                    "detected" => true,
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]));
        $stream = $model->streamAggregated([Message::user("Ada")]);
        iterator_to_array($stream);
        $result = $stream->getReturn();

        self::assertNull($result->redaction);
        self::assertSame("{NAME}", $result->message->text());
    }

    public function testBlockedGuardrailTraceRedactsOutput(): void
    {
        $history = [];
        $model = $this->streamingModel(
            $history,
            body: Json::encode([
                "output" => [
                    "message" => [
                        "role" => "assistant",
                        "content" => [["text" => "secret answer"]],
                    ],
                ],
                "stopReason" => "guardrail_intervened",
                "trace" => [
                    "guardrail" => [
                        "outputAssessments" => [
                            "guard" => [
                                [
                                    "contentPolicy" => [
                                        "filters" => [
                                            [
                                                "action" => "BLOCKED",
                                                "detected" => true,
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]),
            config: [
                "guardrailRedactOutput" => true,
                "guardrailRedactOutputMessage" => "[Output blocked by guardrail]",
            ],
        );
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream);
        $result = $stream->getReturn();

        self::assertSame(
            ["userMessage" => "[Input blocked by guardrail]"],
            $result->redaction,
        );
        self::assertSame(
            "[Output blocked by guardrail]",
            $result->message->text(),
        );
    }

    public function testOrdinaryStopReasonDoesNotRedact(): void
    {
        $history = [];
        $model = $this->streamingModel($history, body: $this->jsonLines([
            ["contentBlockDelta" => ["delta" => ["text" => "ok"]]],
            ["contentBlockStop" => []],
            ["messageStop" => ["stopReason" => "end_turn"]],
            ["metadata" => ["usage" => ["inputTokens" => 1, "outputTokens" => 1]]],
        ]));
        $stream = $model->streamAggregated([Message::user("hi")]);
        iterator_to_array($stream);

        self::assertNull($stream->getReturn()->redaction);
        self::assertSame("ok", $stream->getReturn()->message->text());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function model(
        string $modelId = "anthropic.claude-test",
        array $config = [],
    ): BedrockModel {
        return new BedrockModel(
            modelId: $modelId,
            region: "us-west-2",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            additionalConfig: $config,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @param array<string, mixed> $config
     */
    private function streamingModel(
        array &$history,
        string $body = "",
        array $config = [],
        ?string $apiKey = null,
    ): BedrockModel {
        if ($body === "") {
            $body = Json::encode([
                "output" => [
                    "message" => [
                        "role" => "assistant",
                        "content" => [["text" => "ok"]],
                    ],
                ],
                "stopReason" => "end_turn",
            ]);
        }

        return new BedrockModel(
            modelId: "anthropic.claude-test",
            region: "us-west-2",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $this->mockClient($history, $body),
            additionalConfig: $config,
            apiKey: $apiKey,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private function mockClient(array &$history, string $body = ""): Client
    {
        if ($body === "") {
            $body = Json::encode([
                "output" => [
                    "message" => [
                        "role" => "assistant",
                        "content" => [["text" => "ok"]],
                    ],
                ],
                "stopReason" => "end_turn",
            ]);
        }
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], $body),
        ]));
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
            "base_uri" => "https://example.test",
        ]);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function jsonLines(array $events): string
    {
        return implode(
            "\n",
            array_map(
                static fn(array $event): string => Json::encode($event),
                $events,
            ),
        );
    }

    /**
     * @param array<string, string|null> $values
     */
    private function withEnv(array $values, callable $callback): void
    {
        $previous = [];
        foreach ($values as $name => $value) {
            $current = getenv($name);
            $previous[$name] = $current === false ? null : $current;
            if ($value === null) {
                putenv($name);
            } else {
                putenv($name . "=" . $value);
            }
        }

        try {
            $callback();
        } finally {
            foreach ($previous as $name => $value) {
                if ($value === null) {
                    putenv($name);
                } else {
                    putenv($name . "=" . $value);
                }
            }
        }
    }
}
