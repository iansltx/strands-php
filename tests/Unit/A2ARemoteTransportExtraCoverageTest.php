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
use Strands\A2A\Task;
use Strands\Messages\StopReason;
use Strands\Support\Json;

final class A2ARemoteTransportExtraCoverageTest extends TestCase
{
    public function testTransportHandlesAdditionalHttpStreamShapesAndErrors(): void
    {
        $transport = $this->transport([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(200, [], Json::encode(["other" => []])),
        ]);
        $this->expectRuntimeExceptionFor(
            static fn(): mixed => $transport->dispatch(
                "worker",
                Task::create("hi", "task-dispatch-error"),
            ),
            "A2A response did not contain a task or message payload.",
        );

        $messageTransport = $this->transport([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(
                200,
                ["Content-Type" => "text/event-stream"],
                Utils::streamFor(
                    'data: {"message":{"parts":[{"text":"message only"}]}}',
                ),
            ),
        ]);
        $messageStream = $messageTransport->stream(
            "worker",
            Task::create("hi", "task-message-stream"),
        );
        iterator_to_array($messageStream, false);
        self::assertSame("message only", $messageStream->getReturn()->text);

        $statusTransport = $this->transport([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(
                200,
                ["Content-Type" => "text/event-stream"],
                Utils::streamFor(
                    $this->ssePayloads([
                        [
                            "statusUpdate" => [
                                "taskId" => "task-status-stream",
                                "status" => [
                                    "state" => "TASK_STATE_FAILED",
                                    "message" => [
                                        "parts" => [["text" => "failed now"]],
                                    ],
                                ],
                            ],
                        ],
                    ]),
                ),
            ),
        ]);
        $statusStream = $statusTransport->stream(
            "worker",
            Task::create("hi", "task-status-stream"),
        );
        iterator_to_array($statusStream, false);
        self::assertSame("failed now", $statusStream->getReturn()->text);
        self::assertSame(StopReason::Error, $statusStream->getReturn()->stopReason);

        $emptyTransport = $this->transport([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(
                200,
                ["Content-Type" => "text/event-stream"],
                Utils::streamFor(""),
            ),
        ]);
        $this->expectRuntimeExceptionFor(
            static function () use ($emptyTransport): void {
                $stream = $emptyTransport->stream(
                    "worker",
                    Task::create("hi", "task-empty-stream"),
                );
                iterator_to_array($stream, false);
            },
            "A2A stream ended without a final task, message, or status update payload.",
        );
    }

    public function testTransportCanUseStatusFallbackTextAndPreserveArtifactNames(): void
    {
        $transport = $this->transport([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(
                200,
                ["Content-Type" => "text/event-stream"],
                Utils::streamFor(
                    $this->ssePayloads([
                        [
                            "task" => [
                                "id" => "task-fallback",
                                "artifacts" => [
                                    [
                                        "artifactId" => "artifact-1",
                                        "name" => "named",
                                        "parts" => [],
                                    ],
                                    "ignore",
                                ],
                                "status" => "not-an-array",
                            ],
                        ],
                        [
                            "artifactUpdate" => [
                                "artifact" => [
                                    "artifactId" => "artifact-1",
                                    "parts" => [],
                                ],
                                "append" => true,
                            ],
                        ],
                        [
                            "statusUpdate" => [
                                "taskId" => "task-fallback",
                                "status" => [
                                    "state" => "TASK_STATE_CANCELED",
                                    "message" => [
                                        "parts" => [["text" => "fallback text"]],
                                    ],
                                ],
                            ],
                        ],
                    ]),
                ),
            ),
        ]);

        $stream = $transport->stream(
            "worker",
            Task::create("hi", "task-fallback"),
        );
        iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertSame("fallback text", $result->text);
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame(
            "named",
            $result->metadata["a2aTask"]["artifacts"][0]["name"],
        );
        self::assertSame("TASK_STATE_CANCELED", $result->metadata["a2aTaskState"]);
    }

    public function testTransportCanHandleBlankStatusAndArtifactPayloads(): void
    {
        $transport = $this->transport([
            new Response(200, [], Json::encode($this->agentCard())),
            new Response(
                200,
                [],
                Json::encode([
                    "task" => [
                        "id" => "task-blank",
                        "artifacts" => [
                            ["parts" => "invalid"],
                        ],
                        "status" => [
                            "message" => "invalid",
                        ],
                    ],
                ]),
            ),
        ]);
        $result = $transport->dispatch("worker", Task::create("hi", "task-blank"));

        self::assertSame("", $result->text);
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertArrayNotHasKey("a2aTaskState", $result->metadata);
    }

    /** @param list<Response> $responses */
    private function transport(array $responses): A2ARemoteTransport
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];

        return new A2ARemoteTransport(
            new A2ARemoteConfig(
                endpoint: "https://remote.test",
                client: $this->mockClient($responses, $history),
            ),
        );
    }

    /**
     * @param callable(): mixed $callback
     */
    private function expectRuntimeExceptionFor(callable $callback, string $message): void
    {
        try {
            $callback();
            self::fail("Expected runtime exception.");
        } catch (\RuntimeException $exception) {
            self::assertSame($message, $exception->getMessage());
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
    private function agentCard(): array
    {
        return [
            "name" => "Route Planner",
            "description" => "Plans routes remotely.",
            "version" => "1.0.0",
            "capabilities" => ["streaming" => true],
            "supportedInterfaces" => [[
                "url" => "https://remote.test/a2a",
                "protocolBinding" => "HTTP+JSON",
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
