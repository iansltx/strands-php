<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Strands\A2A\A2AStreamEvent;
use Strands\A2A\HttpHandler;
use Strands\A2A\HttpRequest;
use Strands\A2A\Server;
use Strands\A2A\StreamingTaskExecutor;
use Strands\A2A\Task;
use Strands\A2A\TaskExecutor;
use Strands\A2A\TaskResult;
use Strands\Agent\InvokeOptions;
use Strands\Messages\StopReason;
use Strands\Support\Json;

final class HttpHandlerCoverageTest extends TestCase
{
    public function testHttpHandlerRejectsEmptyBasePathAndCatchesRequestFailures(): void
    {
        try {
            new HttpHandler(new Server(), basePath: "");
            self::fail("Expected empty base path to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A HTTP handler base path must be a non-empty string.",
                $exception->getMessage(),
            );
        }

        $missingExecutorHandler = new Server()->httpHandler(basePath: "/a2a");
        $missingExecutor = $missingExecutorHandler->handle(
            new ServerRequest(
                method: "POST",
                uri: "https://example.test/a2a/message:send",
                body: Utils::streamFor(
                    Json::encode([
                        "executorId" => "missing",
                        "message" => [
                            "messageId" => "task-1",
                            "parts" => [["kind" => "text", "text" => "hello"]],
                        ],
                    ]),
                ),
            ),
        );
        self::assertSame(404, $missingExecutor->statusCode);
        self::assertSame(
            ["error" => 'A2A executor "missing" is not registered.'],
            Json::decodeObject($missingExecutor->body),
        );

        $failingHandler = new Server([
            new class implements TaskExecutor {
                public function id(): string
                {
                    return "worker";
                }

                public function execute(
                    Task $task,
                    ?InvokeOptions $options = null,
                ): TaskResult {
                    throw new \RuntimeException("boom");
                }
            },
        ])->httpHandler(basePath: "/a2a");
        $failing = $failingHandler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode([
                    "message" => [
                        "messageId" => "task-2",
                        "parts" => [["kind" => "text", "text" => "hello"]],
                    ],
                ]),
            ),
        );
        self::assertSame(500, $failing->statusCode);
        self::assertSame(
            ["error" => "boom"],
            Json::decodeObject($failing->body),
        );
    }

    public function testHttpHandlerValidatesRequestContextAndJsonRpcErrorPaths(): void
    {
        $handler = new Server([
            new class implements TaskExecutor {
                public function id(): string
                {
                    return "worker";
                }

                public function execute(
                    Task $task,
                    ?InvokeOptions $options = null,
                ): TaskResult {
                    return new TaskResult(
                        taskId: $task->id,
                        agentId: "worker",
                        text: "need input",
                        stopReason: StopReason::Interrupt,
                    );
                }
            },
        ])->httpHandler(basePath: "/a2a");

        $metadataFallback = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode([
                    "metadata" => "invalid",
                    "message" => [
                        "messageId" => "task-3",
                        "parts" => [["kind" => "text", "text" => "hello"]],
                    ],
                ]),
            ),
        );
        $payload = Json::decodeObject($metadataFallback->body);
        self::assertSame("input-required", $payload["task"]["status"]["state"]);
        self::assertSame(
            "need input",
            $payload["task"]["status"]["message"]["parts"][0]["text"],
        );

        $badParts = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode([
                    "message" => [
                        "messageId" => "task-4",
                        "parts" => "invalid",
                    ],
                ]),
            ),
        );
        self::assertSame(400, $badParts->statusCode);
        self::assertSame(
            ["error" => "A2A request message parts must be an array."],
            Json::decodeObject($badParts->body),
        );

        $unsupported = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode([
                    "message" => [
                        "metadata" => ["executorId" => "worker"],
                        "parts" => [["kind" => "unknown"]],
                    ],
                ]),
            ),
        );
        self::assertSame(400, $unsupported->statusCode);
        self::assertSame(
            ["error" => "A2A request message did not contain supported parts."],
            Json::decodeObject($unsupported->body),
        );

        $jsonRpcMissingExecutor = new Server()->httpHandler(basePath: "/a2a");
        $rpcOutOfBounds = $jsonRpcMissingExecutor->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-1",
                    "method" => "SendMessage",
                    "params" => [
                        "executorId" => "missing",
                        "message" => [
                            "messageId" => "task-5",
                            "parts" => [["kind" => "text", "text" => "hello"]],
                        ],
                    ],
                ]),
            ),
        );
        self::assertSame(
            -32004,
            Json::decodeObject($rpcOutOfBounds->body)["error"]["code"],
        );

        $rpcFailure = new Server([
            new class implements TaskExecutor {
                public function id(): string
                {
                    return "worker";
                }

                public function execute(
                    Task $task,
                    ?InvokeOptions $options = null,
                ): TaskResult {
                    throw new \RuntimeException("rpc boom");
                }
            },
        ])->httpHandler(basePath: "/a2a");
        $rpcError = $rpcFailure->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-2",
                    "method" => "SendMessage",
                    "params" => [
                        "message" => [
                            "messageId" => "task-6",
                            "parts" => [["kind" => "text", "text" => "hello"]],
                        ],
                    ],
                ]),
            ),
        );
        self::assertSame(
            -32603,
            Json::decodeObject($rpcError->body)["error"]["code"],
        );
    }

    public function testHttpHandlerMapsMultiAgentAndDefaultTaskResults(): void
    {
        $handler = new Server([
            new class implements TaskExecutor {
                public function id(): string
                {
                    return "worker";
                }

                public function execute(
                    Task $task,
                    ?InvokeOptions $options = null,
                ): TaskResult {
                    return match ($task->input) {
                        "multi-failed" => new TaskResult(
                            taskId: $task->id,
                            agentId: "worker",
                            text: "multi failed",
                            multiAgentResult: AgentExecutorCoverageTest::multiAgentResultFactory(
                                \Strands\MultiAgent\MultiAgentStatus::Failed,
                                "multi failed",
                                ["alpha"],
                            ),
                        ),
                        "multi-interrupted" => new TaskResult(
                            taskId: $task->id,
                            agentId: "worker",
                            text: "need more",
                            multiAgentResult: AgentExecutorCoverageTest::multiAgentResultFactory(
                                \Strands\MultiAgent\MultiAgentStatus::Interrupted,
                                "need more",
                                ["alpha"],
                            ),
                        ),
                        default => new TaskResult(
                            taskId: $task->id,
                            agentId: "worker",
                            text: "",
                        ),
                    };
                }
            },
        ])->httpHandler(basePath: "/a2a");

        $failed = Json::decodeObject(
            $handler->handle(
                new HttpRequest(
                    "POST",
                    "/a2a/message:send",
                    Json::encode([
                        "message" => [
                            "messageId" => "task-multi-failed",
                            "parts" => [
                                ["kind" => "text", "text" => "multi-failed"],
                            ],
                        ],
                    ]),
                ),
            )->body,
        );
        self::assertSame("failed", $failed["task"]["status"]["state"]);
        self::assertSame(
            "multi failed",
            $failed["task"]["artifacts"][0]["parts"][0]["text"],
        );

        $interrupted = Json::decodeObject(
            $handler->handle(
                new HttpRequest(
                    "POST",
                    "/a2a/message:send",
                    Json::encode([
                        "message" => [
                            "messageId" => "task-multi-interrupted",
                            "parts" => [
                                [
                                    "kind" => "text",
                                    "text" => "multi-interrupted",
                                ],
                            ],
                        ],
                    ]),
                ),
            )->body,
        );
        self::assertSame(
            "input-required",
            $interrupted["task"]["status"]["state"],
        );
        self::assertSame(
            "need more",
            $interrupted["task"]["status"]["message"]["parts"][0]["text"],
        );

        $default = Json::decodeObject(
            $handler->handle(
                new HttpRequest(
                    "POST",
                    "/a2a/message:send",
                    Json::encode([
                        "message" => [
                            "messageId" => "task-default",
                            "parts" => [
                                ["kind" => "text", "text" => "default"],
                            ],
                        ],
                    ]),
                ),
            )->body,
        );
        self::assertSame("completed", $default["task"]["status"]["state"]);
        self::assertArrayNotHasKey("artifacts", $default["task"]);
    }

    public function testHttpHandlerRecordsMalformedStreamEventsAndJsonRpcFallbackResults(): void
    {
        $executor = new class implements StreamingTaskExecutor {
            public function id(): string
            {
                return "worker";
            }

            public function execute(
                Task $task,
                ?InvokeOptions $options = null,
            ): TaskResult {
                return new TaskResult(
                    taskId: $task->id,
                    agentId: "worker",
                    text: "fallback",
                    stopReason: StopReason::EndTurn,
                );
            }

            /** @return \Generator<int, A2AStreamEvent, mixed, TaskResult> */
            public function stream(
                Task $task,
                ?InvokeOptions $options = null,
            ): \Generator {
                if ($task->id === "task-jsonrpc") {
                    if (false) {
                        yield new A2AStreamEvent("noop", []);
                    }

                    return new TaskResult(
                        taskId: $task->id,
                        agentId: "worker",
                        text: "jsonrpc fallback",
                        stopReason: StopReason::EndTurn,
                    );
                }

                yield new A2AStreamEvent("artifactUpdate", [
                    "artifact" => ["artifactId" => "missing-task"],
                ]);
                yield new A2AStreamEvent("artifactUpdate", [
                    "taskId" => "task-stream",
                    "contextId" => "ctx-stream",
                ]);
                yield new A2AStreamEvent("artifactUpdate", [
                    "taskId" => "task-stream",
                    "contextId" => "ctx-stream",
                    "artifact" => ["parts" => []],
                ]);
                yield new A2AStreamEvent("artifactUpdate", [
                    "taskId" => "task-stream",
                    "contextId" => "ctx-stream",
                    "artifact" => [
                        "artifactId" => "artifact-1",
                        "name" => "named",
                        "parts" => [],
                    ],
                ]);
                yield new A2AStreamEvent("statusUpdate", [
                    "contextId" => "ctx-stream",
                ]);
                yield new A2AStreamEvent("statusUpdate", [
                    "taskId" => "task-stream",
                    "contextId" => "ctx-stream",
                ]);

                return new TaskResult(
                    taskId: $task->id,
                    agentId: "worker",
                    text: "",
                    stopReason: StopReason::Error,
                );
            }
        };
        $server = new Server([$executor]);
        $handler = $server->httpHandler(basePath: "/a2a");

        $streamResponse = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:stream",
                Json::encode([
                    "message" => [
                        "messageId" => "task-stream",
                        "parts" => [["kind" => "text", "text" => "hello"]],
                    ],
                ]),
            ),
        );
        self::assertSame(200, $streamResponse->statusCode);
        $stored = $server->taskStore()->find("task-stream");
        self::assertIsArray($stored);
        self::assertSame("ctx-stream", $stored["contextId"]);
        self::assertSame(
            ["artifactId" => "artifact-1", "name" => "named", "parts" => []],
            $stored["artifacts"][0],
        );

        $jsonRpcStream = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-stream",
                    "method" => "SendStreamingMessage",
                    "params" => [
                        "message" => [
                            "messageId" => "task-jsonrpc",
                            "parts" => [["kind" => "text", "text" => "hello"]],
                        ],
                    ],
                ]),
            ),
        );
        self::assertStringContainsString(
            '"jsonrpc":"2.0"',
            $jsonRpcStream->body,
        );
        self::assertStringContainsString(
            '"id":"req-stream"',
            $jsonRpcStream->body,
        );
    }

    public function testHttpHandlerCoversAdditionalRecordingAndNormalizationBranches(): void
    {
        $executor = new class implements StreamingTaskExecutor {
            public function id(): string
            {
                return "worker";
            }

            public function execute(
                Task $task,
                ?InvokeOptions $options = null,
            ): TaskResult {
                return new TaskResult(
                    taskId: $task->id,
                    agentId: "worker",
                    text: "fallback",
                );
            }

            /** @return \Generator<int, A2AStreamEvent, mixed, TaskResult> */
            public function stream(
                Task $task,
                ?InvokeOptions $options = null,
            ): \Generator {
                if ($task->id === "task-jsonrpc-events") {
                    yield new A2AStreamEvent("statusUpdate", [
                        "taskId" => "task-jsonrpc-events",
                        "status" => ["state" => "working"],
                    ]);

                    return new TaskResult(
                        taskId: $task->id,
                        agentId: "worker",
                        text: "done",
                    );
                }

                yield new A2AStreamEvent("task", [
                    "id" => "task-invalid-artifacts",
                    "contextId" => "ctx-invalid",
                    "status" => ["state" => "working"],
                    "artifacts" => "invalid",
                ]);
                yield new A2AStreamEvent("artifactUpdate", [
                    "taskId" => "task-invalid-artifacts",
                    "artifact" => [
                        "artifactId" => "artifact-1",
                        "parts" => [],
                    ],
                ]);
                yield new A2AStreamEvent("statusUpdate", [
                    "taskId" => "task-status-default",
                    "status" => ["state" => "working"],
                ]);

                return new TaskResult(
                    taskId: $task->id,
                    agentId: "worker",
                    text: "done",
                );
            }
        };
        $server = new Server([$executor]);
        $handler = $server->httpHandler(basePath: "/a2a");

        $send = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode([
                    "message" => [
                        "metadata" => "invalid",
                        "messageId" => "task-metadata-string",
                        "parts" => [["kind" => "text", "text" => "hello"]],
                    ],
                ]),
            ),
        );
        self::assertSame(200, $send->statusCode);

        $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:stream",
                Json::encode([
                    "message" => [
                        "messageId" => "task-recording-branches",
                        "parts" => [["kind" => "text", "text" => "hello"]],
                    ],
                ]),
            ),
        );
        $storedArtifactTask = $server
            ->taskStore()
            ->find("task-invalid-artifacts");
        self::assertIsArray($storedArtifactTask);
        self::assertSame(
            ["artifactId" => "artifact-1", "parts" => []],
            $storedArtifactTask["artifacts"][0],
        );
        $storedStatusTask = $server->taskStore()->find("task-status-default");
        self::assertIsArray($storedStatusTask);
        self::assertSame(
            "ctx-task-status-default",
            $storedStatusTask["contextId"],
        );

        $jsonRpcEvents = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-events",
                    "method" => "SendStreamingMessage",
                    "params" => [
                        "message" => [
                            "messageId" => "task-jsonrpc-events",
                            "parts" => [["kind" => "text", "text" => "hello"]],
                        ],
                    ],
                ]),
            ),
        );
        self::assertStringContainsString(
            '"jsonrpc":"2.0"',
            $jsonRpcEvents->body,
        );
        self::assertStringContainsString(
            '"id":"req-events"',
            $jsonRpcEvents->body,
        );

        $normalizePath = \Closure::bind(
            static fn(
                HttpHandler $target,
                string $path,
            ): string => $target->normalizePath($path),
            null,
            HttpHandler::class,
        );
        self::assertInstanceOf(\Closure::class, $normalizePath);
        self::assertSame("/", $normalizePath($handler, ""));
    }

    public function testHttpHandlerCoversAdditionalStreamAndJsonRpcFallbackBranches(): void
    {
        $streamingExecutor = new class implements StreamingTaskExecutor {
            public function id(): string
            {
                return "worker";
            }

            public function execute(
                Task $task,
                ?InvokeOptions $options = null,
            ): TaskResult {
                return new TaskResult(
                    taskId: $task->id,
                    agentId: "worker",
                    text: "fallback",
                );
            }

            /** @return \Generator<int, A2AStreamEvent, mixed, TaskResult> */
            public function stream(
                Task $task,
                ?InvokeOptions $options = null,
            ): \Generator {
                yield new A2AStreamEvent("artifactUpdate", [
                    "taskId" => "updated-task",
                    "artifact" => [
                        "artifactId" => "artifact-1",
                        "name" => "named",
                        "parts" => [],
                    ],
                ]);
                yield new A2AStreamEvent("statusUpdate", [
                    "taskId" => "updated-task",
                ]);

                return new TaskResult(
                    taskId: $task->id,
                    agentId: "worker",
                    text: "",
                );
            }
        };
        $streamHandler = new Server([$streamingExecutor])->httpHandler(
            basePath: "/a2a",
        );
        $streamHandler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:stream",
                Json::encode([
                    "message" => [
                        "messageId" => "task-extra-stream",
                        "parts" => [["kind" => "text", "text" => "hello"]],
                    ],
                ]),
            ),
        );
        $stored = $streamHandler->handle(
            new HttpRequest("GET", "/.well-known/agent-card.json"),
        );
        self::assertSame(200, $stored->statusCode);

        $nonStreamingHandler = new Server([
            new class implements TaskExecutor {
                public function id(): string
                {
                    return "worker";
                }

                public function execute(
                    Task $task,
                    ?InvokeOptions $options = null,
                ): TaskResult {
                    return new TaskResult(
                        taskId: $task->id,
                        agentId: "worker",
                        text: "fallback body",
                    );
                }
            },
        ])->httpHandler(basePath: "/a2a");
        $fallbackStream = $nonStreamingHandler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:stream",
                Json::encode([
                    "message" => [
                        "messageId" => "task-fallback-stream",
                        "parts" => [["kind" => "text", "text" => "hello"]],
                    ],
                ]),
            ),
        );
        self::assertStringContainsString(
            "fallback body",
            $fallbackStream->body,
        );

        $missingMethod = $nonStreamingHandler->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-missing-method",
                    "method" => ["bad"],
                    "params" => [],
                ]),
            ),
        );
        self::assertSame(
            -32601,
            Json::decodeObject($missingMethod->body)["error"]["code"],
        );
    }
}
