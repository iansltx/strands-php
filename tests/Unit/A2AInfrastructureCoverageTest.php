<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Strands\A2A\A2AAgentCard;
use Strands\A2A\A2ARemoteConfig;
use Strands\A2A\HttpRequest;
use Strands\A2A\Server;
use Strands\A2A\Task;
use Strands\A2A\TaskExecutor;
use Strands\A2A\TaskResult;
use Strands\Agent\InvokeOptions;
use Strands\Messages\StopReason;
use Strands\Support\Json;

final class A2AInfrastructureCoverageTest extends TestCase
{
    public function testHttpRequestFromPsrAndHeaderLookupWork(): void
    {
        $psrRequest = new ServerRequest(
            method: "PATCH",
            uri: "https://example.test/a2a/message:send",
            headers: [
                "X-Test" => ["one", "two"],
                "Content-Type" => ["application/json"],
            ],
            body: Utils::streamFor('{"ok":true}'),
        );

        $request = HttpRequest::fromPsr($psrRequest);

        self::assertSame("PATCH", $request->method);
        self::assertSame("/a2a/message:send", $request->path);
        self::assertSame('{"ok":true}', $request->body);
        self::assertSame("one, two", $request->header("x-test"));
        self::assertSame(
            "application/json",
            $request->header("content-type"),
        );
        self::assertNull($request->header("missing"));
    }

    public function testHttpRequestAndRemoteConfigValidateInputsAndDefaults(): void
    {
        try {
            new HttpRequest("", "/a2a");
            self::fail("Expected empty HTTP method to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A HTTP request method must be a non-empty string.",
                $exception->getMessage(),
            );
        }

        try {
            new HttpRequest("GET", "");
            self::fail("Expected empty HTTP path to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A HTTP request path must be a non-empty string.",
                $exception->getMessage(),
            );
        }

        $defaultConfig = new A2ARemoteConfig(
            endpoint: "https://remote.test/api",
            agentCardPath: "agent-card.json",
        );
        self::assertSame(
            "https://remote.test/api/agent-card.json",
            $defaultConfig->discoveredCardUrl(),
        );
        self::assertSame(
            "remote-test-api",
            $defaultConfig->defaultExecutorId(),
        );

        $jsonConfig = new A2ARemoteConfig(
            endpoint: "https://remote.test/card.json",
            agentCardUrl: "https://override.test/card.json",
            executorId: "executor-1",
        );
        self::assertSame(
            "https://override.test/card.json",
            $jsonConfig->discoveredCardUrl(),
        );
        self::assertSame("executor-1", $jsonConfig->defaultExecutorId());

        try {
            new A2ARemoteConfig(endpoint: "");
            self::fail("Expected empty endpoint to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A remote endpoint must be a non-empty string.",
                $exception->getMessage(),
            );
        }

        try {
            new A2ARemoteConfig(
                endpoint: "https://remote.test",
                protocolVersion: "",
            );
            self::fail("Expected empty protocol version to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A protocol version must be a non-empty string.",
                $exception->getMessage(),
            );
        }

        try {
            new A2ARemoteConfig(
                endpoint: "https://remote.test",
                agentCardPath: "",
            );
            self::fail("Expected empty agent card path to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A agent card path must be a non-empty string.",
                $exception->getMessage(),
            );
        }

        try {
            new A2ARemoteConfig(
                endpoint: "https://remote.test",
                headers: ["" => "value"],
            );
            self::fail("Expected invalid remote headers to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A remote headers must use non-empty string names and values.",
                $exception->getMessage(),
            );
        }
    }

    public function testServerRegistersBuildsCardsDispatchesAndFallsBackForNonStreamingExecutors(): void
    {
        $executor = $this->executor("worker", "done");
        $server = new Server([$executor]);

        $card = $server->agentCard("/rpc");
        self::assertSame("/rpc", $card->url);
        self::assertSame("worker", $card->skills[0]["id"]);
        self::assertSame("HTTP+JSON", $card->supportedInterfaces[0]["protocolBinding"]);

        $result = $server->dispatch("worker", Task::create("hello", "task-1"));
        self::assertSame("done", $result->text);
        self::assertSame("task-1", $result->taskId);

        $stream = $server->stream("worker", Task::create("hello", "task-2"));
        self::assertSame([], iterator_to_array($stream, false));
        self::assertSame("done", $stream->getReturn()->text);

        $response = $server->handle(new HttpRequest("GET", "/agent-card.json"));
        $payload = Json::decodeObject($response->body);
        self::assertSame(200, $response->statusCode);
        self::assertSame("Strands A2A Server", $payload["name"]);

        try {
            $server->dispatch("missing", Task::create("hi", "task-3"));
            self::fail("Expected unknown executor dispatch to throw.");
        } catch (\OutOfBoundsException $exception) {
            self::assertSame(
                'A2A executor "missing" is not registered.',
                $exception->getMessage(),
            );
        }

        try {
            $server->register($this->executor("worker", "again"));
            self::fail("Expected duplicate executor id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'A2A executor "worker" is already registered.',
                $exception->getMessage(),
            );
        }

        try {
            $server->register($this->executor("", "bad"));
            self::fail("Expected empty executor id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A executor id must be a non-empty string.",
                $exception->getMessage(),
            );
        }
    }

    public function testHttpHandlerCoversErrorBranchesAliasesAndStreamFallback(): void
    {
        $handler = (new Server([$this->executor("worker", "sent")]))->httpHandler(
            null,
            "/rpc",
            null,
            "https://public.test/rpc",
        );

        $card = Json::decodeObject(
            $handler->handle(new HttpRequest("GET", "/agent-card.json"))->body,
        );
        self::assertSame("https://public.test/rpc", $card["url"]);

        $methodError = $handler->handle(new HttpRequest("GET", "/missing"));
        self::assertSame(405, $methodError->statusCode);
        self::assertSame(
            ["error" => "Method not allowed."],
            Json::decodeObject($methodError->body),
        );

        $notFound = $handler->handle(new HttpRequest("POST", "/missing", "{}"));
        self::assertSame(404, $notFound->statusCode);
        self::assertSame(
            ["error" => "A2A endpoint not found."],
            Json::decodeObject($notFound->body),
        );

        $badSend = $handler->handle(
            new HttpRequest("POST", "/rpc/message:send", "{}"),
        );
        self::assertSame(400, $badSend->statusCode);
        self::assertSame(
            ["error" => "A2A request must include a message object."],
            Json::decodeObject($badSend->body),
        );

        $send = $handler->handle(
            new HttpRequest(
                "POST",
                "/rpc",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-send",
                    "method" => "message/send",
                    "params" => [
                        "message" => [
                            "messageId" => "task-send",
                            "parts" => [["kind" => "text", "text" => "hello"]],
                        ],
                    ],
                ]),
            ),
        );
        $sendPayload = Json::decodeObject($send->body);
        self::assertSame("req-send", $sendPayload["id"]);
        self::assertSame(
            "sent",
            $sendPayload["result"]["task"]["artifacts"][0]["parts"][0]["text"],
        );

        $lookup = $handler->handle(
            new HttpRequest(
                "POST",
                "/rpc",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-get",
                    "method" => "tasks/get",
                    "params" => ["taskId" => "task-send"],
                ]),
            ),
        );
        $lookupPayload = Json::decodeObject($lookup->body);
        self::assertSame("task-send", $lookupPayload["result"]["task"]["id"]);

        $badParams = $handler->handle(
            new HttpRequest(
                "POST",
                "/rpc",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-params",
                    "method" => "SendMessage",
                    "params" => "invalid",
                ]),
            ),
        );
        self::assertSame(
            [
                "jsonrpc" => "2.0",
                "id" => "req-params",
                "error" => [
                    "code" => -32600,
                    "message" => "A2A JSON-RPC params must be an object.",
                ],
            ],
            Json::decodeObject($badParams->body),
        );

        $unknownMethod = $handler->handle(
            new HttpRequest(
                "POST",
                "/rpc",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-method",
                    "method" => "UnknownMethod",
                    "params" => [],
                ]),
            ),
        );
        self::assertSame(
            -32601,
            Json::decodeObject($unknownMethod->body)["error"]["code"],
        );

        $missingTaskId = $handler->handle(
            new HttpRequest(
                "POST",
                "/rpc",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-missing-task",
                    "method" => "GetTask",
                    "params" => [],
                ]),
            ),
        );
        self::assertSame(
            "A2A task lookup requires id or taskId.",
            Json::decodeObject($missingTaskId->body)["error"]["message"],
        );

        $taskNotFound = $handler->handle(
            new HttpRequest(
                "POST",
                "/rpc",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-task-not-found",
                    "method" => "GetTask",
                    "params" => ["id" => "missing-task"],
                ]),
            ),
        );
        self::assertSame(
            -32004,
            Json::decodeObject($taskNotFound->body)["error"]["code"],
        );

        $stream = $handler->handle(
            new HttpRequest(
                "POST",
                "/rpc",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-stream",
                    "method" => "message/stream",
                    "params" => [
                        "message" => [
                            "messageId" => "task-stream",
                            "parts" => [["kind" => "text", "text" => "stream"]],
                        ],
                    ],
                ]),
            ),
        );
        $events = $this->ssePayloads($stream->body);
        self::assertCount(1, $events);
        self::assertSame("req-stream", $events[0]["id"]);
        self::assertSame(
            "completed",
            $events[0]["result"]["task"]["status"]["state"],
        );

        $multiHandler = (new Server([
            $this->executor("first", "one"),
            $this->executor("second", "two"),
        ]))->httpHandler(null, "/rpc");
        $missingExecutor = $multiHandler->handle(
            new HttpRequest(
                "POST",
                "/rpc/message:send",
                Json::encode([
                    "message" => [
                        "messageId" => "task-multi",
                        "parts" => [["kind" => "text", "text" => "hello"]],
                    ],
                ]),
            ),
        );
        self::assertSame(400, $missingExecutor->statusCode);
        self::assertSame(
            [
                "error" => "A2A request must specify executorId when multiple executors are registered.",
            ],
            Json::decodeObject($missingExecutor->body),
        );
    }

    private function executor(string $id, string $text): TaskExecutor
    {
        return new class ($id, $text) implements TaskExecutor {
            public function __construct(
                private string $id,
                private string $text,
            ) {
            }

            public function id(): string
            {
                return $this->id;
            }

            public function execute(
                Task $task,
                ?InvokeOptions $options = null,
            ): TaskResult {
                return new TaskResult(
                    taskId: $task->id,
                    agentId: $this->id,
                    text: $this->text,
                    metadata: [
                        "a2aContextId" => (string) ($task->metadata["a2aContextId"] ?? "ctx-" . $task->id),
                    ],
                    stopReason: StopReason::EndTurn,
                );
            }
        };
    }

    /** @return list<array<string, mixed>> */
    private function ssePayloads(string $body): array
    {
        $payloads = [];
        foreach (explode("\n\n", trim($body)) as $chunk) {
            if ($chunk === "") {
                continue;
            }

            self::assertStringStartsWith("data: ", $chunk);
            $payloads[] = Json::decodeObject(substr($chunk, 6));
        }

        return $payloads;
    }
}
