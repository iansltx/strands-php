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
use Strands\A2A\A2AAgent;
use Strands\A2A\A2AStreamEvent;
use Strands\Messages\StopReason;
use Strands\Support\Json;

final class A2ARemoteAgentTest extends TestCase
{
    public function testRemoteAgentDiscoversCardAndInvokesHttpJsonTask(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(200, [], Json::encode($this->agentCard())),
                new Response(
                    200,
                    [],
                    Json::encode([
                        "task" => [
                            "id" => "remote-task-1",
                            "contextId" => "ctx-1",
                            "status" => [
                                "state" => "TASK_STATE_COMPLETED",
                            ],
                            "artifacts" => [
                                [
                                    "artifactId" => "artifact-1",
                                    "parts" => [["text" => "route ready"]],
                                ],
                            ],
                        ],
                    ]),
                ),
            ],
            $history,
        );

        $agent = A2AAgent::remote(
            "https://remote.test",
            client: $client,
            executorId: "remote-worker",
        );

        $card = $agent->agentCard();
        $result = $agent->invoke("plan the route");

        self::assertSame("Route Planner", $card->name);
        self::assertSame("Route Planner", $agent->name());
        self::assertSame("Plans routes remotely.", $agent->description());
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame("route ready", $result->text());
        self::assertSame(2, count($history));
        self::assertSame(
            "/.well-known/agent-card.json",
            $history[0]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "/a2a/message:send",
            $history[1]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "1.0",
            $history[1]["request"]->getHeaderLine("A2A-Version"),
        );

        $payload = Json::decodeObject(
            (string) $history[1]["request"]->getBody(),
        );
        self::assertSame(
            "plan the route",
            $payload["message"]["parts"][0]["text"],
        );
        self::assertFalse($payload["configuration"]["returnImmediately"]);
        self::assertSame(
            ["text/plain"],
            $payload["configuration"]["acceptedOutputModes"],
        );
    }

    public function testRemoteAgentMapsInputRequiredToInterruptStopReason(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(200, [], Json::encode($this->agentCard())),
                new Response(
                    200,
                    [],
                    Json::encode([
                        "task" => [
                            "id" => "remote-task-2",
                            "contextId" => "ctx-2",
                            "status" => [
                                "state" => "TASK_STATE_INPUT_REQUIRED",
                                "message" => [
                                    "messageId" => "agent-message-1",
                                    "role" => "ROLE_AGENT",
                                    "parts" => [
                                        ["text" => "I need more information."],
                                    ],
                                ],
                            ],
                        ],
                    ]),
                ),
            ],
            $history,
        );

        $agent = A2AAgent::remote(
            "https://remote.test",
            client: $client,
            executorId: "remote-worker",
        );

        $result = $agent->invoke("book the flight");

        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertSame("I need more information.", $result->text());
    }

    public function testRemoteAgentStreamTaskYieldsStreamingEvents(): void
    {
        $history = [];
        $client = $this->mockClient(
            [
                new Response(200, [], Json::encode($this->agentCard())),
                new Response(
                    200,
                    ["Content-Type" => "text/event-stream"],
                    Utils::streamFor(
                        $this->ssePayloads([
                            [
                                "task" => [
                                    "id" => "remote-task-3",
                                    "contextId" => "ctx-3",
                                    "status" => [
                                        "state" => "TASK_STATE_WORKING",
                                    ],
                                ],
                            ],
                            [
                                "artifactUpdate" => [
                                    "taskId" => "remote-task-3",
                                    "contextId" => "ctx-3",
                                    "artifact" => [
                                        "artifactId" => "artifact-1",
                                        "parts" => [["text" => "hello "]],
                                    ],
                                    "append" => false,
                                ],
                            ],
                            [
                                "artifactUpdate" => [
                                    "taskId" => "remote-task-3",
                                    "contextId" => "ctx-3",
                                    "artifact" => [
                                        "artifactId" => "artifact-1",
                                        "parts" => [["text" => "world"]],
                                    ],
                                    "append" => true,
                                    "lastChunk" => true,
                                ],
                            ],
                            [
                                "statusUpdate" => [
                                    "taskId" => "remote-task-3",
                                    "contextId" => "ctx-3",
                                    "status" => [
                                        "state" => "TASK_STATE_COMPLETED",
                                    ],
                                ],
                            ],
                        ]),
                    ),
                ),
            ],
            $history,
        );

        $agent = A2AAgent::remote(
            "https://remote.test",
            client: $client,
            executorId: "remote-worker",
        );

        $stream = $agent->streamTask("say hello");
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertCount(4, $events);
        self::assertContainsOnlyInstancesOf(A2AStreamEvent::class, $events);
        self::assertSame("task", $events[0]->type);
        self::assertSame("artifactUpdate", $events[1]->type);
        self::assertSame("statusUpdate", $events[3]->type);
        self::assertSame("hello world", $result->text);
        self::assertSame(
            StopReason::EndTurn,
            $result->toAgentResult()->stopReason,
        );
        self::assertSame(
            "/a2a/message:stream",
            $history[1]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "text/event-stream",
            $history[1]["request"]->getHeaderLine("Accept"),
        );
    }

    public function testRemoteAgentSupportsJsonRpcInterfaces(): void
    {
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
                        "id" => "request-1",
                        "result" => [
                            "message" => [
                                "messageId" => "message-1",
                                "role" => "ROLE_AGENT",
                                "parts" => [["text" => "rpc complete"]],
                            ],
                        ],
                    ]),
                ),
            ],
            $history,
        );

        $agent = A2AAgent::remote(
            "https://remote.test",
            client: $client,
            executorId: "remote-worker",
        );

        $result = $agent->invoke("run over rpc");

        self::assertSame("rpc complete", $result->text());
        self::assertSame("/rpc", $history[1]["request"]->getUri()->getPath());

        $payload = Json::decodeObject(
            (string) $history[1]["request"]->getBody(),
        );
        self::assertSame("SendMessage", $payload["method"]);
        self::assertSame(
            "run over rpc",
            $payload["params"]["message"]["parts"][0]["text"],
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
            "capabilities" => [
                "streaming" => $streaming,
            ],
            "supportedInterfaces" => [
                [
                    "url" => $interfaceUrl,
                    "protocolBinding" => $binding,
                    "protocolVersion" => "1.0",
                ],
            ],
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
