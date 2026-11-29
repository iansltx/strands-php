<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Messages\Message;
use Strands\Session\FileSessionManager;
use Strands\Session\Session;
use Strands\Session\SessionAgent;
use Strands\Session\SessionMessage;
use Strands\Session\SessionType;
use Strands\Session\SnapshotLocation;
use Strands\Session\SnapshotManifest;

final class FileSessionManagerCoverageTest extends TestCase
{
    public function testSessionAgentAndMessageCrudPreserveCreatedAtDuringUpdates(): void
    {
        $directory = $this->temporaryDirectory();
        $repository = new FileSessionManager($directory);
        $session = new Session(
            "session-1",
            SessionType::Agent,
            "2024-01-01T00:00:00.000000Z",
            "2024-01-01T00:00:00.000000Z",
        );
        $agent = new SessionAgent(
            agentId: "agent-1",
            state: ["count" => 1],
            conversationManagerState: ["removed" => 0],
            internalState: ["model_state" => ["response_id" => "resp-1"]],
            createdAt: "2024-01-02T00:00:00.000000Z",
            updatedAt: "2024-01-02T00:00:00.000000Z",
        );
        $messageOne = new SessionMessage(
            Message::user("ten"),
            10,
            null,
            "2024-01-03T00:00:00.000000Z",
            "2024-01-03T00:00:00.000000Z",
        );
        $messageTwo = new SessionMessage(
            Message::assistant("two"),
            2,
            null,
            "2024-01-04T00:00:00.000000Z",
            "2024-01-04T00:00:00.000000Z",
        );
        $messageThree = new SessionMessage(
            Message::assistant("one"),
            1,
            null,
            "2024-01-05T00:00:00.000000Z",
            "2024-01-05T00:00:00.000000Z",
        );

        try {
            $repository->createSession($session);
            $repository->createAgent("session-1", $agent);
            $repository->createMessage("session-1", "agent-1", $messageOne);
            $repository->createMessage("session-1", "agent-1", $messageTwo);
            $repository->createMessage("session-1", "agent-1", $messageThree);

            $updatedAgent = new SessionAgent(
                agentId: "agent-1",
                state: ["count" => 2],
                conversationManagerState: ["removed" => 1],
                internalState: ["model_state" => ["response_id" => "resp-2"]],
                createdAt: "2099-01-01T00:00:00.000000Z",
                updatedAt: "2024-01-06T00:00:00.000000Z",
            );
            $repository->updateAgent("session-1", $updatedAgent);

            $updatedMessage = new SessionMessage(
                Message::assistant("two updated"),
                2,
                null,
                "2099-01-01T00:00:00.000000Z",
                "2024-01-07T00:00:00.000000Z",
            );
            $repository->updateMessage("session-1", "agent-1", $updatedMessage);
            $repository->redactMessage(
                "session-1",
                "agent-1",
                10,
                Message::assistant("ten redacted"),
            );

            $storedAgent = $repository->readAgent("session-1", "agent-1");
            self::assertInstanceOf(SessionAgent::class, $storedAgent);
            self::assertSame(
                "2024-01-02T00:00:00.000000Z",
                $storedAgent->createdAt,
            );
            self::assertSame(
                "2024-01-06T00:00:00.000000Z",
                $storedAgent->updatedAt,
            );
            self::assertSame(["count" => 2], $storedAgent->state);
            self::assertSame(
                "session-1",
                $repository->readSession("session-1")?->sessionId,
            );

            $messages = $repository->listMessages(
                "session-1",
                "agent-1",
                null,
                -5,
            );
            self::assertSame(
                [1, 2, 10],
                array_map(
                    static fn(
                        SessionMessage $message,
                    ): int => $message->messageId,
                    $messages,
                ),
            );
            self::assertSame(
                [],
                $repository->listMessages("session-1", "agent-1", 0),
            );

            $storedMessage = $repository->readMessage(
                "session-1",
                "agent-1",
                2,
            );
            self::assertInstanceOf(SessionMessage::class, $storedMessage);
            self::assertSame(
                "2024-01-04T00:00:00.000000Z",
                $storedMessage->createdAt,
            );
            self::assertSame(
                "2024-01-07T00:00:00.000000Z",
                $storedMessage->updatedAt,
            );
            self::assertSame(
                "two updated",
                $storedMessage->toMessage()->text(),
            );
            self::assertSame(
                "ten redacted",
                $repository
                    ->readMessage("session-1", "agent-1", 10)
                    ?->toMessage()
                    ->text(),
            );
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testSnapshotsScopedSnapshotsManifestAndDeleteSessionLifecycle(): void
    {
        $directory = $this->temporaryDirectory();
        $repository = new FileSessionManager($directory);
        $location = SnapshotLocation::agent("session-2", "agent-2");
        $snapshot = $this->snapshot("saved");

        try {
            $repository->createSession(new Session("session-2"));
            $repository->saveSnapshot("session-2", "snap-002", $snapshot);
            $repository->saveSnapshot("session-2", "snap-001", $snapshot);

            self::assertSame(
                ["snap-002", "snap-001"],
                $repository->listSnapshotIds("session-2"),
            );
            self::assertSame(
                $snapshot->toArray(),
                $repository->loadSnapshot("session-2", "snap-001")?->toArray(),
            );
            self::assertNull($repository->loadSnapshot("session-2", "missing"));

            $repository->saveScopedSnapshot($location, "001", $snapshot);
            $repository->saveScopedSnapshot($location, "002", $snapshot);
            $repository->saveScopedSnapshot(
                $location,
                "latest",
                $snapshot,
                true,
            );

            self::assertSame(
                ["002"],
                $repository->listScopedSnapshotIds(
                    $location,
                    limit: 1,
                    startAfter: "001",
                ),
            );
            $expectedScopedSnapshot = Snapshot::fromArray(
                $snapshot->toStorageArray(),
            )->toArray();
            self::assertSame(
                $expectedScopedSnapshot,
                $repository->loadScopedSnapshot($location, "001")?->toArray(),
            );
            self::assertSame(
                $expectedScopedSnapshot,
                $repository->loadScopedSnapshot($location)?->toArray(),
            );

            $defaultManifest = $repository->loadManifest($location);
            self::assertSame(
                SnapshotManifest::SCHEMA_VERSION,
                $defaultManifest->schemaVersion,
            );
            self::assertNotSame("", $defaultManifest->toArray()["updatedAt"]);

            $repository->saveManifest(
                $location,
                new SnapshotManifest(updatedAt: "2024-01-08T00:00:00.000000Z"),
            );
            self::assertSame(
                "2024-01-08T00:00:00.000000Z",
                $repository->loadManifest($location)->updatedAt,
            );

            $multiAgent = new class {
                public string $id = "graph-1";
                /** @var array<string, mixed> */
                public array $state = ["type" => "graph", "step" => 1];
            };
            $repository->createMultiAgent("session-2", $multiAgent);
            self::assertSame(
                ["type" => "graph", "step" => 1],
                $repository->readMultiAgent("session-2", "graph-1"),
            );

            $updatedMultiAgent = new class {
                public string $id = "graph-1";
                /** @var array<string, mixed> */
                public array $state = ["type" => "graph", "step" => 2];
            };
            $repository->updateMultiAgent("session-2", $updatedMultiAgent);
            self::assertSame(
                ["type" => "graph", "step" => 2],
                $repository->readMultiAgent("session-2", "graph-1"),
            );

            $repository->deleteSession("session-2");

            self::assertNull($repository->readSession("session-2"));
            self::assertSame([], $repository->listSnapshotIds("session-2"));
            self::assertNull(
                $repository->readMultiAgent("session-2", "graph-1"),
            );
            self::assertNull($repository->loadScopedSnapshot($location));
            self::assertSame([], $repository->listScopedSnapshotIds($location));
            self::assertFalse(is_dir($directory . "/session_session-2"));
            self::assertFalse(is_dir($directory . "/session-2"));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testFileSessionManagerRejectsInvalidAndMissingOperations(): void
    {
        $directory = $this->temporaryDirectory();
        $repository = new FileSessionManager($directory);
        $repository->createSession(new Session("session-3"));

        try {
            $repository->createSession(new Session("session-3"));
            self::fail("Expected duplicate session creation to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Session "session-3" already exists.',
                $exception->getMessage(),
            );
        }

        try {
            $repository->updateAgent("session-3", new SessionAgent("missing"));
            self::fail("Expected missing agent update to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Agent "missing" does not exist in session "session-3".',
                $exception->getMessage(),
            );
        }

        try {
            $repository->updateMessage(
                "session-3",
                "agent-1",
                new SessionMessage(Message::assistant("missing"), 1),
            );
            self::fail("Expected missing message update to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Message "1" does not exist for agent "agent-1" in session "session-3".',
                $exception->getMessage(),
            );
        }

        try {
            $repository->redactMessage(
                "session-3",
                "agent-1",
                1,
                Message::assistant("redacted"),
            );
            self::fail("Expected missing message redaction to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Message "1" does not exist.',
                $exception->getMessage(),
            );
        }

        try {
            $repository->readMessage("session-3", "agent-1", -1);
            self::fail("Expected negative message id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Session message id must not be negative.",
                $exception->getMessage(),
            );
        }

        $missingMultiAgent = new class {
            public string $id = "graph-missing";
            /** @var array<string, mixed> */
            public array $state = ["ok" => true];
        };
        try {
            $repository->updateMultiAgent("session-3", $missingMultiAgent);
            self::fail("Expected missing multi-agent update to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Multi-agent "graph-missing" does not exist in session "session-3".',
                $exception->getMessage(),
            );
        }

        $invalidIdMultiAgent = new class {
            public function id(): string
            {
                return "";
            }

            /** @return array<string, mixed> */
            public function serializeState(): array
            {
                return ["ok" => true];
            }
        };
        try {
            $repository->createMultiAgent("session-3", $invalidIdMultiAgent);
            self::fail("Expected invalid multi-agent id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Multi-agent object must expose a non-empty id.",
                $exception->getMessage(),
            );
        }

        $invalidStateMultiAgent = new class {
            public function id(): string
            {
                return "graph-1";
            }
        };
        try {
            $repository->createMultiAgent("session-3", $invalidStateMultiAgent);
            self::fail("Expected invalid multi-agent serialization to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Multi-agent object must expose serializeState().",
                $exception->getMessage(),
            );
        } finally {
            $this->removeDirectory($directory);
        }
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

    private function temporaryDirectory(): string
    {
        $directory =
            sys_get_temp_dir() .
            DIRECTORY_SEPARATOR .
            uniqid("strands-file-session-", true);
        if (!mkdir($directory, 0700) && !is_dir($directory)) {
            throw new \RuntimeException(
                sprintf("Unable to create temporary directory: %s", $directory),
            );
        }

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === "." || $entry === "..") {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            @unlink($path);
        }

        @rmdir($directory);
    }
}
