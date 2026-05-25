<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Messages\Message;
use Strands\Session\RepositorySessionManager;
use Strands\Session\Session;
use Strands\Session\SessionAgent;
use Strands\Session\SessionMessage;
use Strands\Session\SnapshotLocation;
use Strands\Session\SnapshotManifest;
use Strands\Tests\Fixtures\InMemorySessionRepository;

final class RepositorySessionManagerCoverageTest extends TestCase
{
    public function testManagedConstructorCreatesSessionAndDelegatesCrudOperations(): void
    {
        $repository = new InMemorySessionRepository();
        $manualManager = new RepositorySessionManager($repository);
        $manualManager->createSession(new Session("manual-session"));

        $manager = new RepositorySessionManager(
            "managed-session",
            $repository,
            static fn(): string => "generated-scoped-snapshot",
        );
        $agent = new SessionAgent(
            agentId: "agent-1",
            state: ["count" => 1],
            conversationManagerState: ["removed" => 0],
            internalState: ["model_state" => ["response_id" => "resp-1"]],
        );
        $message = SessionMessage::fromMessage(Message::assistant("first"), 1);

        $manager->createAgent("managed-session", $agent);
        $manager->updateAgent(
            "managed-session",
            new SessionAgent(
                agentId: "agent-1",
                state: ["count" => 2],
                conversationManagerState: ["removed" => 1],
                internalState: ["model_state" => ["response_id" => "resp-2"]],
            ),
        );
        $manager->createMessage("managed-session", "agent-1", $message);
        $manager->updateMessage(
            "managed-session",
            "agent-1",
            SessionMessage::fromMessage(Message::assistant("updated"), 1),
        );

        $multiAgent = new class {
            public string $id = "graph-1";

            /** @var array<string, mixed> */
            public array $state = ["step" => 1];
        };
        $manager->createMultiAgent("managed-session", $multiAgent);

        $updatedMultiAgent = new class {
            public string $id = "graph-1";

            /** @var array<string, mixed> */
            public array $state = ["step" => 2];
        };
        $manager->updateMultiAgent("managed-session", $updatedMultiAgent);

        $location = SnapshotLocation::agent("managed-session", "agent-1");
        $snapshotId = $manager->saveSnapshotAt(
            $location,
            $this->snapshot("saved"),
        );
        $latestId = $manager->saveSnapshotAt(
            $location,
            $this->snapshot("latest"),
            isLatest: true,
        );
        $manager->saveManifest(
            $location,
            new SnapshotManifest(updatedAt: "2024-01-01T00:00:00.000000Z"),
        );

        self::assertSame(
            "manual-session",
            $manualManager->readSession("manual-session")?->sessionId,
        );
        self::assertSame(
            "managed-session",
            $manager->readSession("managed-session")?->sessionId,
        );
        self::assertSame(
            ["count" => 2],
            $manager->readAgent("managed-session", "agent-1")?->state,
        );
        self::assertSame(
            "updated",
            $manager
                ->readMessage("managed-session", "agent-1", 1)
                ?->toMessage()
                ->text(),
        );
        self::assertCount(
            1,
            $manager->listMessages("managed-session", "agent-1"),
        );
        self::assertSame(
            ["step" => 2],
            $manager->readMultiAgent("managed-session", "graph-1"),
        );
        self::assertSame("generated-scoped-snapshot", $snapshotId);
        self::assertSame("latest", $latestId);
        self::assertSame(
            ["generated-scoped-snapshot"],
            $manager->listSnapshotIdsAt($location),
        );
        self::assertSame(
            "saved",
            $manager
                ->loadSnapshotAt($location, "generated-scoped-snapshot")
                ?->messages[0]->text(),
        );
        self::assertSame(
            "2024-01-01T00:00:00.000000Z",
            $manager->loadManifest($location)->updatedAt,
        );
    }

    public function testInitializeAndSyncMultiAgentCoverCreateDeserializeAndUpdatePaths(): void
    {
        $repository = new InMemorySessionRepository();
        $manager = new RepositorySessionManager("managed-session", $repository);

        $existing = new class {
            public string $id = "graph-existing";

            /** @var array<string, mixed> */
            public array $state = ["step" => 1];
        };
        $repository->createMultiAgent("managed-session", $existing);

        $hydrated = new class {
            public string $id = "graph-existing";

            /** @var array<string, mixed> */
            public array $state = [];

            /** @param array<string, mixed> $state */
            public function deserializeState(array $state): void
            {
                $this->state = $state;
            }
        };
        $manager->initializeMultiAgent($hydrated);

        $created = new class {
            public string $id = "graph-created";

            /** @var array<string, mixed> */
            public array $state = ["step" => 2];
        };
        $manager->initializeMultiAgent($created);

        $synced = new class {
            public string $id = "graph-synced";

            /** @var array<string, mixed> */
            public array $state = ["step" => 3];
        };
        $manager->syncMultiAgent($synced);
        $synced->state = ["step" => 4];
        $manager->syncMultiAgent($synced);

        self::assertSame(["step" => 1], $hydrated->state);
        self::assertSame(
            ["step" => 2],
            $repository->readMultiAgent("managed-session", "graph-created"),
        );
        self::assertSame(
            ["step" => 4],
            $repository->readMultiAgent("managed-session", "graph-synced"),
        );
    }

    public function testRepositorySessionManagerValidatesConstructorSessionResolutionAndIds(): void
    {
        try {
            new RepositorySessionManager("missing-repository");
            self::fail(
                "Expected invalid managed-session construction to throw.",
            );
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "RepositorySessionManager requires a SessionRepository when constructed with a session id.",
                $exception->getMessage(),
            );
        }

        $repository = new InMemorySessionRepository();
        $manager = new RepositorySessionManager($repository);
        $multiAgent = new class {
            public string $id = "graph-no-session";

            /** @var array<string, mixed> */
            public array $state = ["step" => 1];
        };

        try {
            $manager->initializeMultiAgent($multiAgent);
            self::fail("Expected missing session id to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                "A session id is required for fine-grained session operations.",
                $exception->getMessage(),
            );
        }

        $invalidMultiAgent = new class {
            public function id(): string
            {
                return "";
            }
        };

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Multi-agent object must expose a non-empty id.",
        );
        $manager->syncMultiAgent($invalidMultiAgent, "managed-session");
    }

    private function snapshot(string $text): Snapshot
    {
        return new Snapshot(
            messages: [Message::assistant($text)],
            appState: ["count" => 1],
            modelState: ["response_id" => "resp_1"],
            systemPrompt: "Prompt",
            conversationManagerClass: SlidingWindowConversationManager::class,
            conversationManagerState: ["windowSize" => 2],
            interruptState: [],
        );
    }
}
