<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\A2A\A2AAgentCard;
use Strands\A2A\A2AStreamEvent;
use Strands\A2A\HttpResponse;
use Strands\A2A\InMemoryTaskStore;
use Strands\A2A\Task;
use Strands\A2A\TaskResult;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;

final class A2AAndMessagePolishCoverageTest extends TestCase
{
    public function testMessageFactoriesRoundTripMetadataAndToolUseExtraction(): void
    {
        $toolUse = new ToolUseBlock("lookup", "tool-1", ["q" => "php"]);
        $userMessage = Message::user(new TextBlock("hello"));
        $assistantMessage = new Message(
            Role::Assistant,
            [new TextBlock("done"), $toolUse, new JsonBlock(["ok" => true])],
            ["source" => "agent"],
        );
        $hydrated = Message::fromArray($assistantMessage->toArray());

        self::assertSame("hello", $userMessage->text());
        self::assertSame(["source" => "agent"], $hydrated->metadata);
        self::assertSame("done", $hydrated->text());
        self::assertCount(1, $hydrated->toolUses());
        self::assertSame("lookup", $hydrated->toolUses()[0]->name);
        self::assertSame($assistantMessage->toArray(), $assistantMessage->jsonSerialize());
        self::assertSame($assistantMessage->toArray(), $hydrated->toArray());
    }

    public function testAgentCardSupportsStreamingInterfaceSelectionAndMetadataFallbacks(): void
    {
        $card = A2AAgentCard::fromArray([
            "name" => "Worker",
            "description" => "Handles tasks.",
            "version" => "1.0.0",
            "url" => "https://fallback.test/a2a",
            "capabilities" => ["streaming" => true],
            "defaultInputModes" => ["text/plain", 1],
            "defaultOutputModes" => ["application/json"],
            "skills" => [["id" => "worker"], "ignore"],
            "supportedInterfaces" => [
                [
                    "url" => "https://rpc.test",
                    "protocolBinding" => "jsonrpc",
                ],
                [
                    "url" => "https://http.test",
                    "protocolBinding" => "HTTP+JSON",
                ],
                ["protocolBinding" => "missing-url"],
            ],
            "extra" => ["kept" => true],
        ]);

        self::assertTrue($card->supportsStreaming());
        self::assertSame("https://http.test", $card->preferredInterface()["url"]);
        self::assertSame(
            "https://rpc.test",
            $card->preferredInterface(["jsonrpc"])["url"],
        );
        self::assertSame(
            ["kept" => true],
            $card->jsonSerialize()["extra"],
        );

        $fallbackInterfaceCard = new A2AAgentCard(
            name: "Fallback",
            description: "Fallback interface.",
            version: "1.0.0",
            supportedInterfaces: [["url" => "https://first.test"]],
        );
        self::assertSame(
            "https://first.test",
            $fallbackInterfaceCard->preferredInterface(["missing"])["url"],
        );

        $urlFallbackCard = new A2AAgentCard(
            name: "UrlFallback",
            description: "Fallback to URL.",
            version: "1.0.0",
            url: "https://url-only.test",
            capabilities: ["streaming" => false],
        );
        self::assertFalse($urlFallbackCard->supportsStreaming());
        self::assertSame(
            [
                "url" => "https://url-only.test",
                "protocolBinding" => "HTTP+JSON",
            ],
            $urlFallbackCard->preferredInterface(["missing"]),
        );

        $emptyCard = new A2AAgentCard(
            name: "Empty",
            description: "Empty",
            version: "1.0.0",
        );
        self::assertNull($emptyCard->preferredInterface());
    }

    public function testTaskAndTaskResultSerializeAndInferStopReasons(): void
    {
        $task = Task::create(
            input: "hello",
            id: "task-1",
            metadata: ["trace" => "seed"],
            content: [new TextBlock("hello")],
        );
        self::assertSame(
            [
                "id" => "task-1",
                "input" => "hello",
                "metadata" => ["trace" => "seed"],
                "content" => [["text" => "hello"]],
            ],
            $task->jsonSerialize(),
        );

        $agentResult = new TaskResult(
            taskId: "task-2",
            agentId: "worker",
            text: "done",
            stopReason: StopReason::Cancelled,
        );
        $converted = $agentResult->toAgentResult("hello", ["trace" => "seed"]);
        self::assertSame(StopReason::Cancelled, $converted->stopReason);
        self::assertSame("hello", $converted->messages[0]->text());
        self::assertSame(["trace" => "seed"], $converted->invocationState);

        $multiAgentInterrupted = new TaskResult(
            taskId: "task-3",
            agentId: "worker",
            text: "interrupt",
            multiAgentResult: AgentExecutorCoverageTest::multiAgentResultFactory(
                \Strands\MultiAgent\MultiAgentStatus::Interrupted,
                "interrupt",
                ["alpha"],
            ),
        );
        self::assertSame(
            StopReason::Interrupt,
            $multiAgentInterrupted->toAgentResult()->stopReason,
        );

        $multiAgentFailed = new TaskResult(
            taskId: "task-4",
            agentId: "worker",
            text: "failed",
            multiAgentResult: AgentExecutorCoverageTest::multiAgentResultFactory(
                \Strands\MultiAgent\MultiAgentStatus::Failed,
                "failed",
                ["alpha"],
            ),
        );
        self::assertSame(
            StopReason::Error,
            $multiAgentFailed->toAgentResult()->stopReason,
        );
        self::assertArrayHasKey("multiAgentResult", $multiAgentFailed->jsonSerialize());

        $passthroughAgent = new TaskResult(
            taskId: "task-5",
            agentId: "worker",
            text: "unused",
            agentResult: $converted,
        );
        self::assertSame($converted, $passthroughAgent->toAgentResult());
        self::assertArrayHasKey("agentResult", $passthroughAgent->jsonSerialize());

        try {
            Task::create("hello", "");
            self::fail("Expected empty task id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A task id must be a non-empty string.",
                $exception->getMessage(),
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "A2A task and agent ids must be non-empty strings.",
        );
        new TaskResult("", "", "invalid");
    }

    public function testTaskStoreHttpResponseAndStreamEventHelpers(): void
    {
        $store = new InMemoryTaskStore();
        $store->save(["id" => "task-1", "state" => "working"]);

        self::assertSame(["id" => "task-1", "state" => "working"], $store->find("task-1"));
        self::assertSame(["task-1" => ["id" => "task-1", "state" => "working"]], $store->all());

        try {
            $store->save(["state" => "missing-id"]);
            self::fail("Expected invalid task store record to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A task store records must include a non-empty id.",
                $exception->getMessage(),
            );
        }

        $jsonResponse = HttpResponse::json(["ok" => true], 201);
        self::assertSame(201, $jsonResponse->statusCode);
        self::assertSame("application/json", $jsonResponse->headers["Content-Type"]);
        self::assertSame('{"ok":true}', $jsonResponse->body);

        $eventStream = HttpResponse::eventStream([["id" => 1], ["id" => 2]], 202);
        self::assertSame(202, $eventStream->statusCode);
        self::assertSame("text/event-stream", $eventStream->headers["Content-Type"]);
        self::assertStringContainsString("data: {\"id\":1}", $eventStream->body);
        self::assertStringContainsString("data: {\"id\":2}", $eventStream->body);

        $event = new A2AStreamEvent("artifactUpdate", ["taskId" => "task-1"]);
        self::assertSame(
            ["type" => "artifactUpdate", "data" => ["taskId" => "task-1"]],
            $event->jsonSerialize(),
        );

        try {
            new HttpResponse(99);
            self::fail("Expected invalid HTTP status code to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "A2A HTTP response status code must be valid.",
                $exception->getMessage(),
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "A2A stream event type must be a non-empty string.",
        );
        new A2AStreamEvent("", []);
    }
}
