<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\Message;
use Strands\Session\S3SessionManager;
use Strands\Session\Session;
use Strands\Session\SessionAgent;
use Strands\Session\SessionMessage;
use Strands\Session\SessionType;
use Strands\Session\SnapshotLocation;
use Strands\Session\SnapshotManifest;
use Strands\Support\Json;

final class S3SessionManagerCoverageTest extends TestCase
{
    public function testStoredSessionResourcesRoundTripAndUseEnvironmentCredentials(): void
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $session = new Session(
            "session 1",
            SessionType::Agent,
            "2024-01-01T00:00:00.000000Z",
            "2024-01-01T00:00:00.000000Z",
        );
        $agent = new SessionAgent(
            agentId: "agent 1",
            state: ["count" => 1],
            conversationManagerState: ["removed" => 0],
            internalState: ["model_state" => ["response_id" => "resp-1"]],
            createdAt: "2024-01-02T00:00:00.000000Z",
            updatedAt: "2024-01-02T00:00:00.000000Z",
        );
        $message = new SessionMessage(
            Message::assistant("stored"),
            10,
            null,
            "2024-01-03T00:00:00.000000Z",
            "2024-01-03T00:00:00.000000Z",
        );
        $multiAgentState = ["step" => 1];
        $mock = new MockHandler([
            new Response(404),
            new Response(200),
            new Response(200, [], Json::encode($session->toDict())),
            new Response(200),
            new Response(200, [], Json::encode($agent->toDict())),
            new Response(200, [], Json::encode($agent->toDict())),
            new Response(200),
            new Response(200),
            new Response(200, [], Json::encode($message->toDict())),
            new Response(200, [], Json::encode($message->toDict())),
            new Response(200),
            new Response(
                200,
                [],
                $this->listResponseXml([
                    "archive/sessions/session_session%201/agents/agent_agent%201/messages/message_2.json",
                    "archive/sessions/session_session%201/agents/agent_agent%201/messages/message_10.json",
                    "archive/sessions/session_session%201/agents/agent_agent%201/messages/notes.txt",
                ]),
            ),
            new Response(200, [], Json::encode($message->toDict())),
            new Response(200),
            new Response(200, [], Json::encode($multiAgentState)),
            new Response(200, [], Json::encode($multiAgentState)),
            new Response(200),
        ]);
        $client = $this->mockClient($mock, $history);

        $manager = $this->withAwsEnvironment(
            [
                "AWS_REGION" => "us-west-2",
                "AWS_ACCESS_KEY_ID" => "AKIAFROMENV",
                "AWS_SECRET_ACCESS_KEY" => "secret-from-env",
                "AWS_SESSION_TOKEN" => "token-from-env",
            ],
            static fn(): S3SessionManager => new S3SessionManager(
                bucket: "snapshot-bucket",
                prefix: "archive/sessions",
                client: $client,
                endpoint: "https://example.test:9443",
                clock: static fn(): \DateTimeImmutable => new \DateTimeImmutable(
                    "2024-01-02T03:04:05Z",
                ),
            ),
        );

        $manager->createSession($session);
        $storedSession = $manager->readSession("session 1");
        $manager->createAgent("session 1", $agent);
        $storedAgent = $manager->readAgent("session 1", "agent 1");
        $manager->updateAgent(
            "session 1",
            new SessionAgent(
                agentId: "agent 1",
                state: ["count" => 2],
                conversationManagerState: ["removed" => 1],
                internalState: ["model_state" => ["response_id" => "resp-2"]],
                createdAt: "2099-01-01T00:00:00.000000Z",
                updatedAt: "2024-01-04T00:00:00.000000Z",
            ),
        );
        $manager->createMessage("session 1", "agent 1", $message);
        $storedMessage = $manager->readMessage("session 1", "agent 1", 10);
        $manager->updateMessage(
            "session 1",
            "agent 1",
            new SessionMessage(
                Message::assistant("updated"),
                10,
                null,
                "2099-01-01T00:00:00.000000Z",
                "2024-01-05T00:00:00.000000Z",
            ),
        );
        $listedMessages = $manager->listMessages(
            "session 1",
            "agent 1",
            1,
            1,
        );
        $multiAgent = new class {
            public string $id = "graph-1";

            /** @var array<string, mixed> */
            public array $state = ["step" => 1];
        };
        $manager->createMultiAgent("session 1", $multiAgent);
        $storedMultiAgent = $manager->readMultiAgent("session 1", "graph-1");
        $updatedMultiAgent = new class {
            public string $id = "graph-1";

            /** @var array<string, mixed> */
            public array $state = ["step" => 2];
        };
        $manager->updateMultiAgent("session 1", $updatedMultiAgent);

        self::assertSame("session 1", $storedSession?->sessionId);
        self::assertSame(["count" => 1], $storedAgent?->state);
        self::assertSame("stored", $storedMessage?->toMessage()->text());
        self::assertCount(1, $listedMessages);
        self::assertSame(10, $listedMessages[0]->messageId);
        self::assertSame(["step" => 1], $storedMultiAgent);

        self::assertSame("PUT", $history[1]["request"]->getMethod());
        self::assertSame(
            "/snapshot-bucket/archive/sessions/session_session%201/session.json",
            $history[1]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "token-from-env",
            $history[1]["request"]->getHeaderLine("x-amz-security-token"),
        );
        self::assertSame(
            "example.test:9443",
            $history[1]["request"]->getHeaderLine("host"),
        );

        $updatedAgentPayload = Json::decodeObject(
            (string) $history[6]["request"]->getBody(),
        );
        self::assertSame(
            "2024-01-02T00:00:00.000000Z",
            $updatedAgentPayload["created_at"],
        );
        self::assertSame(["count" => 2], $updatedAgentPayload["state"]);

        $updatedMessagePayload = Json::decodeObject(
            (string) $history[10]["request"]->getBody(),
        );
        self::assertSame(
            "2024-01-03T00:00:00.000000Z",
            $updatedMessagePayload["created_at"],
        );
        self::assertSame(
            "updated",
            $updatedMessagePayload["message"]["content"][0]["text"],
        );

        parse_str((string) $history[11]["request"]->getUri()->getQuery(), $query);
        self::assertSame("2", $query["list-type"] ?? null);
        self::assertSame(
            "archive/sessions/session_session%201/agents/agent_agent%201/messages/",
            $query["prefix"] ?? null,
        );
        self::assertSame(
            ["step" => 2],
            Json::decodeObject((string) $history[16]["request"]->getBody()),
        );
    }

    public function testScopedSnapshotsManifestAndDeleteLifecycleAreHandled(): void
    {
        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $location = SnapshotLocation::agent("session 2", "agent 2");
        $snapshot = $this->snapshot("scoped");
        $manifest = new SnapshotManifest(updatedAt: "2024-01-06T00:00:00.000000Z");
        $mock = new MockHandler([
            new Response(200),
            new Response(200),
            new Response(200, [], Json::encode($snapshot->toStorageArray())),
            new Response(200, [], Json::encode($snapshot->toStorageArray())),
            new Response(
                200,
                [],
                $this->listResponseXml([
                    "archive/sessions/session%202/scopes/agent/agent%202/snapshots/immutable_history/snapshot_001.json",
                    "archive/sessions/session%202/scopes/agent/agent%202/snapshots/immutable_history/snapshot_002%20v.json",
                    "archive/sessions/session%202/scopes/agent/agent%202/snapshots/immutable_history/readme.txt",
                ]),
            ),
            new Response(404),
            new Response(200),
            new Response(200, [], Json::encode($manifest->toArray())),
            new Response(
                200,
                [],
                $this->listResponseXml([
                    "archive/sessions/session%202/snap-b.json",
                    "archive/sessions/session%202/snap-a.json",
                ]),
            ),
            new Response(404),
            new Response(204),
        ]);
        $manager = new S3SessionManager(
            bucket: "snapshot-bucket",
            prefix: "archive/sessions",
            region: "us-east-1",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $this->mockClient($mock, $history),
            endpoint: "https://example.test",
            clock: static fn(): \DateTimeImmutable => new \DateTimeImmutable(
                "2024-01-02T03:04:05Z",
            ),
        );

        $manager->saveScopedSnapshot($location, "001", $snapshot);
        $manager->saveScopedSnapshot($location, "latest", $snapshot, true);
        $storedHistory = $manager->loadScopedSnapshot($location, "001");
        $storedLatest = $manager->loadScopedSnapshot($location);
        $scopedIds = $manager->listScopedSnapshotIds($location, 1, "001");
        $defaultManifest = $manager->loadManifest($location);
        $manager->saveManifest($location, $manifest);
        $storedManifest = $manager->loadManifest($location);
        $manager->deleteSession("session 2");

        self::assertInstanceOf(Snapshot::class, $storedHistory);
        self::assertInstanceOf(Snapshot::class, $storedLatest);
        self::assertSame(["002 v"], $scopedIds);
        self::assertSame(
            SnapshotManifest::SCHEMA_VERSION,
            $defaultManifest->schemaVersion,
        );
        self::assertNotSame("", $defaultManifest->toArray()["updatedAt"]);
        self::assertSame("2024-01-06T00:00:00.000000Z", $storedManifest->updatedAt);
        self::assertSame("DELETE", $history[9]["request"]->getMethod());
        self::assertSame("DELETE", $history[10]["request"]->getMethod());
        self::assertSame(
            "/snapshot-bucket/archive/sessions/session%202/snap-b.json",
            $history[9]["request"]->getUri()->getPath(),
        );
        self::assertSame(
            "/snapshot-bucket/archive/sessions/session%202/snap-a.json",
            $history[10]["request"]->getUri()->getPath(),
        );
    }

    public function testS3SessionManagerRejectsMisconfigurationMalformedResponsesAndMissingUpdates(): void
    {
        $this->expectAwsConfigurationFailure();

        /** @var array<int, array<string, mixed>> $history */
        $history = [];
        $manager = new S3SessionManager(
            bucket: "snapshot-bucket",
            prefix: "archive/sessions",
            region: "us-east-1",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: $this->mockClient(
                new MockHandler([
                    new Response(404),
                    new Response(404),
                    new Response(404),
                    new Response(404),
                    new Response(404),
                    new Response(404),
                    new Response(404),
                    new Response(404),
                    new Response(200, [], "<invalid"),
                    new Response(200, [], "<invalid"),
                    new Response(200, [], "<invalid"),
                ]),
                $history,
            ),
            endpoint: "https://example.test",
            clock: static fn(): \DateTimeImmutable => new \DateTimeImmutable(
                "2024-01-02T03:04:05Z",
            ),
        );
        $location = SnapshotLocation::agent("session-3", "agent-3");

        self::assertNull($manager->readSession("session-3"));
        self::assertNull($manager->readAgent("session-3", "agent-3"));
        self::assertNull($manager->readMessage("session-3", "agent-3", 1));
        self::assertNull($manager->readMultiAgent("session-3", "graph-3"));
        self::assertNull($manager->loadScopedSnapshot($location));

        try {
            $manager->updateAgent("session-3", new SessionAgent("agent-3"));
            self::fail("Expected missing S3 agent update to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Agent "agent-3" does not exist in session "session-3".',
                $exception->getMessage(),
            );
        }

        try {
            $manager->updateMessage(
                "session-3",
                "agent-3",
                SessionMessage::fromMessage(Message::assistant("missing"), 1),
            );
            self::fail("Expected missing S3 message update to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Message "1" does not exist for agent "agent-3" in session "session-3".',
                $exception->getMessage(),
            );
        }

        $multiAgent = new class {
            public string $id = "graph-3";

            /** @var array<string, mixed> */
            public array $state = ["step" => 1];
        };
        try {
            $manager->updateMultiAgent("session-3", $multiAgent);
            self::fail("Expected missing S3 multi-agent update to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Multi-agent "graph-3" does not exist in session "session-3".',
                $exception->getMessage(),
            );
        }

        try {
            $manager->list("session-3");
            self::fail("Expected malformed snapshot listing to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'Unable to parse S3 snapshot listing for session "session-3".',
                $exception->getMessage(),
            );
        }

        try {
            $manager->listMessages("session-3", "agent-3");
            self::fail("Expected malformed object listing to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                "Unable to parse S3 object listing.",
                $exception->getMessage(),
            );
        }

        try {
            $manager->listScopedSnapshotIds($location);
            self::fail("Expected malformed scoped object listing to throw.");
        } catch (\RuntimeException $exception) {
            self::assertSame(
                "Unable to parse S3 object listing.",
                $exception->getMessage(),
            );
        }

        try {
            $manager->readMessage("session-3", "agent-3", -1);
            self::fail("Expected negative message id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Session message id must not be negative.",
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
            $manager->createMultiAgent("session-3", $invalidIdMultiAgent);
            self::fail("Expected invalid multi-agent id to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Multi-agent object must expose a non-empty id.",
                $exception->getMessage(),
            );
        }

        $invalidStateMultiAgent = new class {
            public string $id = "graph-4";
        };
        try {
            $manager->createMultiAgent("session-3", $invalidStateMultiAgent);
            self::fail("Expected invalid multi-agent serialization to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Multi-agent object must expose serializeState().",
                $exception->getMessage(),
            );
        }

        $invalidClockManager = new S3SessionManager(
            bucket: "snapshot-bucket",
            prefix: "archive/sessions",
            region: "us-east-1",
            accessKeyId: "AKIAEXAMPLE",
            secretAccessKey: "secret",
            client: new Client(),
            endpoint: "https://example.test",
            clock: static fn(): string => "invalid",
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "S3 session clock must return an instance of DateTimeInterface.",
        );
        $invalidClockManager->readSession("session-3");
    }

    private function expectAwsConfigurationFailure(): void
    {
        $this->withAwsEnvironment(
            [
                "AWS_REGION" => null,
                "AWS_ACCESS_KEY_ID" => null,
                "AWS_SECRET_ACCESS_KEY" => null,
                "AWS_SESSION_TOKEN" => null,
            ],
            static function (): void {
                try {
                    $manager = new S3SessionManager(bucket: "snapshot-bucket", accessKeyId: 'incomplete', client: new Client(['handler' => new MockHandler()]));
                    $manager->readSession('snapshot');
                    self::fail("Expected an incomplete AWS credential pair to throw.");
                } catch (ConfigurationException $exception) {
                    self::assertSame(
                        'AWS access key ID and secret access key must be configured together.',
                        $exception->getMessage(),
                    );
                }
            },
        );
    }

    /**
     * @param array<string, string|null> $values
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withAwsEnvironment(array $values, callable $callback): mixed
    {
        $names = [
            "AWS_REGION",
            "AWS_ACCESS_KEY_ID",
            "AWS_SECRET_ACCESS_KEY",
            "AWS_SESSION_TOKEN",
        ];
        $previous = [];
        foreach ($names as $name) {
            $previous[$name] = getenv($name);
        }

        foreach ($values as $name => $value) {
            if ($value === null) {
                putenv($name);
                continue;
            }

            putenv($name . "=" . $value);
        }

        try {
            return $callback();
        } finally {
            foreach ($names as $name) {
                if ($previous[$name] === false) {
                    putenv($name);
                    continue;
                }

                putenv($name . "=" . $previous[$name]);
            }
        }
    }

    /** @param list<string> $keys */
    private function listResponseXml(array $keys): string
    {
        $contents = "";
        foreach ($keys as $key) {
            $contents .=
                "<Contents><Key>" .
                htmlspecialchars($key, ENT_XML1) .
                "</Key></Contents>";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' .
            '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">' .
            $contents .
            "</ListBucketResult>";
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

    /**
     * @param MockHandler $mock
     * @param array<int, array<string, mixed>> $history
     * @param-out list<array<string, mixed>> $history
     */
    private function mockClient(MockHandler $mock, array &$history): Client
    {
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        return new Client([
            "handler" => $stack,
            "base_uri" => "https://example.test",
        ]);
    }
}
