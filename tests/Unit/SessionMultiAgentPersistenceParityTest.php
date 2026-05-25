<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Messages\Message;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\Swarm;
use Strands\Session\FileSessionManager;
use Strands\Session\RepositorySessionManager;
use Strands\Session\Session;
use Strands\Session\SessionAgent;
use Strands\Session\SessionMessage;
use Strands\Session\SessionType;
use Strands\Session\SnapshotLocation;
use Strands\Session\SnapshotManifest;
use Strands\Tests\Fixtures\MultiAgent\PersistentFakeOrchestrator;

final class SessionMultiAgentPersistenceParityTest extends TestCase
{
    public function testFineGrainedSessionRepositoryCrudPaginationAndRedaction(): void
    {
        $directory = $this->temporaryDirectory();
        $repository = new FileSessionManager($directory);
        $session = new Session("session-1", SessionType::Agent);
        $agent = new SessionAgent(
            agentId: "agent-1",
            state: ["foo" => "bar"],
            conversationManagerState: ["removed" => 0],
            internalState: ["model_state" => ["response_id" => "resp-1"]],
        );

        $repository->createSession($session);
        $repository->createAgent("session-1", $agent);
        $repository->createMessage(
            "session-1",
            "agent-1",
            SessionMessage::fromMessage(Message::user("first"), 0),
        );
        $repository->createMessage(
            "session-1",
            "agent-1",
            SessionMessage::fromMessage(Message::assistant("secret"), 1),
        );

        $page = $repository->listMessages(
            sessionId: "session-1",
            agentId: "agent-1",
            limit: 1,
            offset: 1,
        );
        $repository->updateMessage(
            "session-1",
            "agent-1",
            $page[0]->withRedaction(Message::assistant("redacted")),
        );

        self::assertSame(
            "session-1",
            $repository->readSession("session-1")?->sessionId,
        );
        self::assertSame(
            ["foo" => "bar"],
            $repository->readAgent("session-1", "agent-1")?->state,
        );
        self::assertSame(1, $page[0]->messageId);
        self::assertSame(
            "redacted",
            $repository
                ->readMessage("session-1", "agent-1", 1)
                ?->toMessage()
                ->text(),
        );
    }

    public function testScopedSnapshotLocationManifestAndMultiAgentCrud(): void
    {
        $directory = $this->temporaryDirectory();
        $repository = new FileSessionManager($directory);
        $manager = new RepositorySessionManager(
            "session-2",
            $repository,
            static fn(): string => "snapshot-2",
        );
        $location = SnapshotLocation::multiAgent("session-2", "graph-1");
        $snapshot = Snapshot::multiAgent("graph-1", [
            "currentNodeId" => "writer",
            "readyNodeIds" => ["writer"],
        ]);
        $manifest = new SnapshotManifest(updatedAt: "2024-01-01T00:00:00.000Z");

        $historyId = $manager->saveSnapshotAt(
            $location,
            $snapshot,
            isLatest: false,
        );
        $manager->saveSnapshotAt($location, $snapshot, "latest", true);
        $manager->saveManifest($location, $manifest);

        $multiAgent = new class {
            public function id(): string
            {
                return "graph-1";
            }

            /** @return array<string, mixed> */
            public function serializeState(): array
            {
                return ["type" => "graph", "id" => "graph-1"];
            }
        };
        $manager->createMultiAgent("session-2", $multiAgent);

        self::assertSame("snapshot-2", $historyId);
        self::assertSame([$historyId], $manager->listSnapshotIdsAt($location));
        self::assertSame(
            "graph-1",
            $manager->loadSnapshotAt($location)?->data()["orchestratorId"],
        );
        self::assertSame(
            "2024-01-01T00:00:00.000Z",
            $manager->loadManifest($location)->toArray()["updatedAt"],
        );
        self::assertSame(
            ["type" => "graph", "id" => "graph-1"],
            $manager->readMultiAgent("session-2", "graph-1"),
        );
    }

    public function testGraphStateSerializationRestoresExecutableCompletedState(): void
    {
        $graph = GraphBuilder::create()
            ->addNode("router", $this->orchestrator("router", "route:writer"))
            ->addNode("writer", $this->orchestrator("writer", "draft complete"))
            ->addEdge("router", "writer")
            ->build();
        $result = $graph->run("write");
        $state = $graph->serializeState($result);

        $restoredWriter = $this->orchestrator("writer", "should not execute");
        $restoredGraph = GraphBuilder::create()
            ->addNode(
                "router",
                $this->orchestrator("router", "should not execute"),
            )
            ->addNode("writer", $restoredWriter)
            ->addEdge("router", "writer")
            ->build();
        $restoredGraph->deserializeState($state);
        $restored = $restoredGraph->run("ignored");

        self::assertSame(MultiAgentStatus::Completed, $restored->status());
        self::assertSame(["router", "writer"], $restored->path());
        self::assertSame("draft complete", $restored->text());
        self::assertSame(0, $restoredWriter->calls());
        self::assertSame(["router", "writer"], $state["path"]);
        self::assertArrayHasKey("nodeResults", $state);
    }

    public function testSwarmStateSerializationRestoresExecutableCompletedState(): void
    {
        $swarm = new Swarm(
            [
                "alpha" => $this->orchestrator("alpha", "alpha note"),
                "beta" => $this->orchestrator("beta", "beta final"),
            ],
            entryMemberId: "alpha",
        );
        $result = $swarm->run("coordinate");
        $state = $swarm->serializeState($result);

        $restoredBeta = $this->orchestrator("beta", "should not execute");
        $restoredSwarm = new Swarm(
            [
                "alpha" => $this->orchestrator("alpha", "should not execute"),
                "beta" => $restoredBeta,
            ],
            entryMemberId: "alpha",
        );
        $restoredSwarm->deserializeState($state);
        $restored = $restoredSwarm->run("ignored");

        self::assertSame(MultiAgentStatus::Completed, $restored->status());
        self::assertSame(["alpha", "beta"], $restored->path());
        self::assertSame("beta final", $restored->text());
        self::assertSame(0, $restoredBeta->calls());
        self::assertArrayHasKey("memberResults", $state);
        self::assertSame("beta", $state["handoffs"][0]["toMemberId"]);
    }

    private function orchestrator(
        string $id,
        string $text,
    ): PersistentFakeOrchestrator {
        return new PersistentFakeOrchestrator($id, $text);
    }

    private function temporaryDirectory(): string
    {
        $directory =
            sys_get_temp_dir() .
            "/strands-session-parity-" .
            bin2hex(random_bytes(4));
        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException(
                "Unable to create temporary directory.",
            );
        }

        return $directory;
    }
}
