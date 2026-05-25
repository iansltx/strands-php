<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Session\Session;
use Strands\Session\SessionAgent;
use Strands\Session\SessionMessage;
use Strands\Session\SessionType;
use Strands\Session\SnapshotLocation;
use Strands\Session\SnapshotManifest;
use Strands\Session\SnapshotScope;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class SessionValueObjectCoverageTest extends TestCase
{
    public function testSessionAndSnapshotManifestRoundTripAndValidation(): void
    {
        $session = Session::fromDict([
            "sessionId" => "session-1",
            "sessionType" => SessionType::MultiAgent->value,
            "createdAt" => "2024-01-01T00:00:00.000000Z",
            "updatedAt" => "2024-01-02T00:00:00.000000Z",
        ]);

        self::assertSame("session-1", $session->sessionId);
        self::assertSame(SessionType::MultiAgent, $session->sessionType);
        self::assertSame(
            [
                "session_id" => "session-1",
                "session_type" => SessionType::MultiAgent->value,
                "created_at" => "2024-01-01T00:00:00.000000Z",
                "updated_at" => "2024-01-02T00:00:00.000000Z",
            ],
            $session->toArray(),
        );
        self::assertSame($session->toArray(), $session->jsonSerialize());

        $manifest = SnapshotManifest::fromArray([
            "schema_version" => "2.0",
            "updated_at" => "2024-01-03T00:00:00.000000Z",
        ]);
        self::assertSame("2.0", $manifest->schemaVersion);
        self::assertSame(
            "2024-01-03T00:00:00.000000Z",
            $manifest->toArray()["updatedAt"],
        );
        self::assertSame($manifest->toArray(), $manifest->jsonSerialize());
        self::assertNotSame(
            "",
            SnapshotManifest::default()->toArray()["updatedAt"],
        );

        try {
            new Session("");
            self::fail("Expected empty session id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Session id must be a non-empty string.",
                $exception->getMessage(),
            );
        }
    }

    public function testSnapshotLocationRoundTripAndValidation(): void
    {
        $agentLocation = SnapshotLocation::agent("session-1", "agent-1");
        $multiLocation = SnapshotLocation::multiAgent("session-1", "graph-1");
        $hydrated = SnapshotLocation::fromArray([
            "session_id" => "session-2",
            "scope" => SnapshotScope::MultiAgent->value,
            "scope_id" => "graph-2",
        ]);

        self::assertSame(
            [
                "sessionId" => "session-1",
                "scope" => SnapshotScope::Agent->value,
                "scopeId" => "agent-1",
            ],
            $agentLocation->toArray(),
        );
        self::assertSame(
            $agentLocation->toArray(),
            $agentLocation->jsonSerialize(),
        );
        self::assertSame(SnapshotScope::MultiAgent, $multiLocation->scope);
        self::assertSame("graph-2", $hydrated->scopeId);

        try {
            new SnapshotLocation("", SnapshotScope::Agent, "agent-1");
            self::fail("Expected empty session id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Session id must be a non-empty string.",
                $exception->getMessage(),
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Scope id must not contain path separators.",
        );
        new SnapshotLocation("session-1", SnapshotScope::Agent, "agent/1");
    }

    public function testSessionAgentCanHydrateFromAgentDictAndReinitializeState(): void
    {
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text("hello")]),
                messages: [Message::assistant("seed")],
                systemPrompt: "Prompt",
                appState: ["foo" => "bar"],
                modelState: ["response_id" => "resp-1"],
                id: "agent-1",
                name: "Agent One",
            ),
        );
        $sessionAgent = SessionAgent::fromAgent($agent);

        self::assertSame("agent-1", $sessionAgent->agentId);
        self::assertSame(["foo" => "bar"], $sessionAgent->state);
        self::assertSame(
            ["response_id" => "resp-1"],
            $sessionAgent->internalState["model_state"],
        );
        self::assertArrayHasKey(
            "interrupt_state",
            $sessionAgent->internalState,
        );

        $dictHydrated = SessionAgent::fromDict([
            "agentId" => "agent-1",
            "state" => ["count" => 2, 5 => "ignored"],
            "conversationManagerState" => ["windowSize" => 10, 1 => "ignored"],
            "internalState" => [
                "model_state" => ["response_id" => "resp-2"],
                "interrupt_state" => ["interrupts" => [], "activated" => false],
                3 => "ignored",
            ],
            "createdAt" => "2024-01-01T00:00:00.000000Z",
            "updatedAt" => "2024-01-02T00:00:00.000000Z",
        ]);
        $dictHydrated->initializeInternalState($agent);
        $snapshot = $agent->takeSnapshot();

        self::assertSame(["count" => 2], $snapshot->appState);
        self::assertSame(["response_id" => "resp-2"], $snapshot->modelState);
        self::assertSame(
            10,
            $snapshot->conversationManagerState["windowSize"] ?? null,
        );
        self::assertSame(
            10,
            $snapshot->conversationManagerState["window_size"] ?? null,
        );
        self::assertSame("Prompt", $snapshot->systemPrompt);
        self::assertSame(
            "2024-01-01T00:00:00.000000Z",
            $dictHydrated->withCreatedAt("2024-01-01T00:00:00.000000Z")
                ->createdAt,
        );
        self::assertSame(
            "2024-01-02T00:00:00.000000Z",
            $dictHydrated->updatedAt,
        );

        try {
            new SessionAgent("");
            self::fail("Expected empty session agent id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Session agent id must be a non-empty string.",
                $exception->getMessage(),
            );
        }
    }

    public function testSessionMessageAndMessageHydrationCoverRedactionMetadataAndValidation(): void
    {
        $sessionMessage = SessionMessage::fromDict([
            "messageId" => 7,
            "message" => [
                "role" => "assistant",
                "content" => [
                    ["text" => "visible"],
                    ["json" => ["ok" => true]],
                ],
                "metadata" => ["source" => "agent"],
            ],
            "redactMessage" => [
                "role" => "assistant",
                "content" => [["text" => "redacted"]],
            ],
            "createdAt" => "2024-01-01T00:00:00.000000Z",
            "updatedAt" => "2024-01-02T00:00:00.000000Z",
        ]);

        self::assertSame("redacted", $sessionMessage->toMessage()->text());
        self::assertSame(
            ["source" => "agent"],
            $sessionMessage->message->metadata,
        );
        self::assertSame(
            "2024-01-01T00:00:00.000000Z",
            $sessionMessage->withCreatedAt("2024-01-01T00:00:00.000000Z")
                ->createdAt,
        );
        self::assertSame(
            "2024-01-02T00:00:00.000000Z",
            $sessionMessage->updatedAt,
        );
        self::assertSame(
            "override",
            $sessionMessage
                ->withRedaction(Message::assistant("override"))
                ->toMessage()
                ->text(),
        );
        self::assertSame(
            $sessionMessage->toArray(),
            $sessionMessage->jsonSerialize(),
        );

        $message = Message::assistant([
            ["text" => "hello"],
            new JsonBlock(["ok" => true]),
        ]);
        self::assertSame("hello", $message->text());
        self::assertInstanceOf(JsonBlock::class, $message->content[1]);

        try {
            SessionMessage::fromDict(["message" => "invalid"]);
            self::fail("Expected invalid session message payload to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Session message payload must contain a message object.",
                $exception->getMessage(),
            );
        }

        try {
            SessionMessage::fromDict([
                "message" => ["role" => []],
            ]);
            self::fail("Expected invalid session message fields to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Session message must contain role and content fields.",
                $exception->getMessage(),
            );
        }

        try {
            Message::assistant([new TextBlock("ok"), "bad"]);
            self::fail("Expected invalid message content item to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Message content arrays may only contain ContentBlock or array values.",
                $exception->getMessage(),
            );
        }
    }
}
