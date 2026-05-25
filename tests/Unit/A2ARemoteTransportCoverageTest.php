<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Strands\A2A\A2ARemoteConfig;
use Strands\A2A\A2ARemoteTransport;
use Strands\A2A\A2AStreamEvent;
use Strands\A2A\Task;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Support\Json;

final class A2ARemoteTransportCoverageTest extends TestCase
{
    public function testDispatchHttpJsonUsesMetadataAndExtractsRichArtifactText(): void
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $client = $this->mockClient(
            [
                new Response(200, [], Json::encode($this->agentCard())),
                new Response(
                    200,
                    [],
                    Json::encode([
                        "task" => [
                            "id" => "remote-task",
                            "contextId" => "ctx-remote",
                            "status" => ["state" => "TASK_STATE_COMPLETED"],
                            "artifacts" => [
                                [
                                    "artifactId" => "artifact-1",
                                    "parts" => [
                                        ["data" => ["count" => 2]],
                                        ["json" => ["ok" => true]],
                                        ["file" => ["uri" => "s3://bucket/object"]],
                                        [
                                            "file" => [
                                                "url" => "https://files.test/object",
                                            ],
                                        ],
                                        ["file" => ["name" => "guide.pdf"]],
                                        ["url" => "https://top.test/item"],
                                    ],
                                ],
                            ],
                        ],
                    ]),
                ),
            ],
            $history,
        );
        $transport = new A2ARemoteTransport(
            new A2ARemoteConfig(
                endpoint: "https://remote.test",
                client: $client,
                headers: ["X-Test" => "1"],
            ),
        );
        $task = Task::create(
            input: "ignored",
            id: "task-1",
            metadata: [
                "a2aContextId" => "ctx-1",
                "a2aTaskId" => "task-remote",
                "a2aReferenceTaskIds" => ["ref-1", 2, "ref-2"],
                "extra" => "value",
            ],
            content: [new TextBlock("hello")],
        );

        $result = $transport->dispatch("remote-worker", $task);

        self::assertSame(
            '{"count":2}{"ok":true}s3://bucket/objecthttps://files.test/object[File: guide.pdf]https://top.test/item',
            $result->text,
        );
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame("ctx-remote", $result->metadata["a2aContextId"]);
        self::assertSame(
            "TASK_STATE_COMPLETED",
            $result->metadata["a2aTaskState"],
        );

        $payload = Json::decodeObject((string) $history[1]["request"]->getBody());
        self::assertSame("ctx-1", $payload["message"]["contextId"]);
        self::assertSame("task-remote", $payload["message"]["taskId"]);
        self::assertSame(
            ["ref-1", "ref-2"],
            $payload["message"]["referenceTaskIds"],
        );
        self::assertSame(
            [["kind" => "text", "text" => "hello"]],
            $payload["message"]["parts"],
        );
        self::assertSame(["extra" => "value"], $payload["metadata"]);
        self::assertSame("1.0", $history[1]["request"]->getHeaderLine("A2A-Version"));
        self::assertSame("1", $history[1]["request"]->getHeaderLine("X-Test"));
    }

    public function testTransportCachesDiscoveredCardAndFallsBackWhenStreamingDisabled(): void
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $client = $this->mockClient(
            [
                new Response(200, [], Json::encode($this->agentCard(streaming: false))),
                new Response(
                    200,
                    [],
                    Json::encode([
                        "task" => [
                            "id" => "remote-task-2",
                            "contextId" => "ctx-2",
                            "status" => ["state" => "TASK_STATE_COMPLETED"],
                            "artifacts" => [
                                [
                                    "artifactId" => "artifact-1",
                                    "parts" => [["text" => "fallback"]],
                                ],
                            ],
                        ],
                    ]),
                ),
            ],
            $history,
        );
        $transport = new A2ARemoteTransport(
            new A2ARemoteConfig(endpoint: "https://remote.test", client: $client),
        );

        $card = $transport->discoverAgentCard();
        $stream = $transport->stream(
            "remote-worker",
            Task::create("hello", "task-2"),
        );
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertFalse($card->supportsStreaming());
        self::assertSame([], $events);
        self::assertSame("fallback", $result->text);
        self::assertCount(2, $history);
        self::assertSame(
            "/a2a/message:send",
            $history[1]["request"]->getUri()->getPath(),
        );
    }

    public function testTransportSupportsJsonRpcDispatchAndStatusOnlyStreamResults(): void
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $client = $this->mockClient(
            [
                new Response(
                    200,
                    [],
                    Json::encode(
                        $this->agentCard(
                            binding: "JSONRPC",
                            interfaceUrl: "https://remote.test/rpc",
                        ),
                    ),
                ),
                new Response(
                    200,
                    [],
                    Json::encode([
                        "jsonrpc" => "2.0",
                        "id" => "task-3",
                        "result" => [
                            "message" => [
                                "messageId" => "message-1",
                                "parts" => [["text" => "rpc complete"]],
                            ],
                        ],
                    ]),
                ),
            ],
            $history,
        );
        $transport = new A2ARemoteTransport(
            new A2ARemoteConfig(endpoint: "https://remote.test", client: $client),
        );

        $result = $transport->dispatch(
            "remote-worker",
            Task::create("hello", "task-3"),
        );

        self::assertSame("rpc complete", $result->text);
        self::assertSame("/rpc", $history[1]["request"]->getUri()->getPath());
        self::assertSame(
            "SendMessage",
            Json::decodeObject((string) $history[1]["request"]->getBody())["method"],
        );

        /** @var array<int, array<string, mixed>> $streamHistory */
        $streamHistory = [];
        $streamTransport = new A2ARemoteTransport(
            new A2ARemoteConfig(
                endpoint: "https://remote.test",
                client: $this->mockClient(
                    [
                        new Response(
                            200,
                            [],
                            Json::encode(
                                $this->agentCard(
                                    binding: "JSONRPC",
                                    interfaceUrl: "https://remote.test/rpc",
                                ),
                            ),
                        ),
                        new Response(
                            200,
                            ["Content-Type" => "text/event-stream"],
                            Utils::streamFor(
                                $this->ssePayloads([
                                    [
                                        "jsonrpc" => "2.0",
                                        "id" => "task-4",
                                        "result" => [
                                            "statusUpdate" => [
                                                "taskId" => "task-4",
                                                "status" => [
                                                    "state" => "TASK_STATE_INPUT_REQUIRED",
                                                    "message" => [
                                                        "parts" => [["text" => "Need input"]],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ]),
                            ),
                        ),
                    ],
                    $streamHistory,
                ),
            ),
        );

        $stream = $streamTransport->stream(
            "remote-worker",
            Task::create("hello", "task-4"),
        );
        $events = iterator_to_array($stream, false);
        $streamResult = $stream->getReturn();

        self::assertCount(1, $events);
        self::assertContainsOnlyInstancesOf(A2AStreamEvent::class, $events);
        self::assertSame("statusUpdate", $events[0]->type);
        self::assertSame("Need input", $streamResult->text);
        self::assertSame(StopReason::Interrupt, $streamResult->stopReason);
        self::assertSame(
            "SendStreamingMessage",
            Json::decodeObject((string) $streamHistory[1]["request"]->getBody())["method"],
        );
    }

    public function testTransportRejectsBadInterfacesAndErrorResponses(): void
    {
        $this->expectTransportException(
            [new Response(500)],
            static fn(A2ARemoteTransport $transport): mixed => $transport->discoverAgentCard(),
            "A2A agent card discovery failed with status 500.",
        );
        $this->expectTransportException(
            [new Response(200, [], Json::encode([
                "name" => "Broken",
                "description" => "Broken",
                "version" => "1.0.0",
                "supportedInterfaces" => [],
            ]))],
            static fn(A2ARemoteTransport $transport): mixed => $transport->dispatch(
                "remote-worker",
                Task::create("hello", "task-5"),
            ),
            "A2A agent card did not expose a supported remote interface.",
        );
        $this->expectTransportException(
            [new Response(200, [], Json::encode([
                "name" => "Broken",
                "description" => "Broken",
                "version" => "1.0.0",
                "supportedInterfaces" => [[
                    "url" => "",
                    "protocolBinding" => "HTTP+JSON",
                ]],
            ]))],
            static fn(A2ARemoteTransport $transport): mixed => $transport->dispatch(
                "remote-worker",
                Task::create("hello", "task-6"),
            ),
            "A2A agent interface URL must be a non-empty string.",
        );
        $this->expectTransportException(
            [
                new Response(200, [], Json::encode($this->agentCard())),
                new Response(500),
            ],
            static fn(A2ARemoteTransport $transport): mixed => $transport->dispatch(
                "remote-worker",
                Task::create("hello", "task-7"),
            ),
            "A2A request failed with status 500.",
        );
        $this->expectTransportException(
            [
                new Response(200, [], Json::encode($this->agentCard())),
                new Response(
                    200,
                    ["Content-Type" => "text/event-stream"],
                    Utils::streamFor($this->ssePayloads([["unknown" => ["id" => "x"]]])),
                ),
            ],
            static function (A2ARemoteTransport $transport): void {
                $stream = $transport->stream(
                    "remote-worker",
                    Task::create("hello", "task-8"),
                );
                iterator_to_array($stream, false);
            },
            "A2A stream payload did not contain a supported event type.",
        );
        $this->expectTransportException(
            [
                new Response(
                    200,
                    [],
                    Json::encode(
                        $this->agentCard(
                            binding: "JSONRPC",
                            interfaceUrl: "https://remote.test/rpc",
                        ),
                    ),
                ),
                new Response(200, [], Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "task-9",
                    "error" => ["message" => "bad rpc"],
                ])),
            ],
            static fn(A2ARemoteTransport $transport): mixed => $transport->dispatch(
                "remote-worker",
                Task::create("hello", "task-9"),
            ),
            "A2A JSON-RPC request failed: bad rpc.",
        );
        $this->expectTransportException(
            [
                new Response(
                    200,
                    [],
                    Json::encode(
                        $this->agentCard(
                            binding: "JSONRPC",
                            interfaceUrl: "https://remote.test/rpc",
                        ),
                    ),
                ),
                new Response(200, [], Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "task-10",
                ])),
            ],
            static fn(A2ARemoteTransport $transport): mixed => $transport->dispatch(
                "remote-worker",
                Task::create("hello", "task-10"),
            ),
            "A2A JSON-RPC response did not include a result object.",
        );
        $this->expectTransportException(
            [
                new Response(
                    200,
                    [],
                    Json::encode(
                        $this->agentCard(
                            binding: "JSONRPC",
                            interfaceUrl: "https://remote.test/rpc",
                        ),
                    ),
                ),
                new Response(
                    200,
                    ["Content-Type" => "text/event-stream"],
                    Utils::streamFor($this->ssePayloads([[
                        "jsonrpc" => "2.0",
                        "id" => "task-11",
                        "error" => ["message" => "stream bad"],
                    ]])),
                ),
            ],
            static function (A2ARemoteTransport $transport): void {
                $stream = $transport->stream(
                    "remote-worker",
                    Task::create("hello", "task-11"),
                );
                iterator_to_array($stream, false);
            },
            "A2A JSON-RPC stream failed: stream bad.",
        );
        $this->expectTransportException(
            [
                new Response(
                    200,
                    [],
                    Json::encode(
                        $this->agentCard(
                            binding: "JSONRPC",
                            interfaceUrl: "https://remote.test/rpc",
                        ),
                    ),
                ),
                new Response(
                    200,
                    ["Content-Type" => "text/event-stream"],
                    Utils::streamFor($this->ssePayloads([[
                        "jsonrpc" => "2.0",
                        "id" => "task-12",
                    ]])),
                ),
            ],
            static function (A2ARemoteTransport $transport): void {
                $stream = $transport->stream(
                    "remote-worker",
                    Task::create("hello", "task-12"),
                );
                iterator_to_array($stream, false);
            },
            "A2A JSON-RPC stream payload did not include a result object.",
        );
    }

    /**
     * @param list<Response> $responses
     * @param callable(A2ARemoteTransport): mixed $callback
     */
    private function expectTransportException(
        array $responses,
        callable $callback,
        string $expectedMessage,
    ): void {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $transport = new A2ARemoteTransport(
            new A2ARemoteConfig(
                endpoint: "https://remote.test",
                client: $this->mockClient($responses, $history),
            ),
        );

        try {
            $callback($transport);
            self::fail("Expected remote transport failure.");
        } catch (\RuntimeException $exception) {
            self::assertSame($expectedMessage, $exception->getMessage());
        }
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
            "base_uri" => "https://remote.test",
        ]);
    }

    /** @return array<string, mixed> */
    private function agentCard(
        string $binding = "HTTP+JSON",
        string $interfaceUrl = "https://remote.test/a2a",
        bool $streaming = true,
    ): array {
        return [
            "name" => "Route Planner",
            "description" => "Plans routes remotely.",
            "version" => "1.0.0",
            "capabilities" => ["streaming" => $streaming],
            "supportedInterfaces" => [[
                "url" => $interfaceUrl,
                "protocolBinding" => $binding,
                "protocolVersion" => "1.0",
            ]],
            "defaultInputModes" => ["text/plain"],
            "defaultOutputModes" => ["text/plain"],
            "skills" => [],
        ];
    }

    /** @param list<array<string, mixed>> $payloads */
    private function ssePayloads(array $payloads): string
    {
        $encoded = [];
        foreach ($payloads as $payload) {
            $encoded[] = "data: " . Json::encode($payload) . "\n\n";
        }

        return implode("", $encoded);
    }
}
