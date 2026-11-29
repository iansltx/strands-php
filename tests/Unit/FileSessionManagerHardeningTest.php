<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Messages\Message;
use Strands\Session\FileSessionManager;
use Strands\Session\Session;
use Strands\Session\SessionAgent;
use Strands\Session\SessionMessage;
use Strands\Session\SnapshotLocation;
use Strands\Session\SnapshotManifest;

final class FileSessionManagerHardeningTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryPaths as $path) {
            $this->removeEntry($path);
        }
        $this->temporaryPaths = [];
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeIdentifiers(): iterable
    {
        yield "exact parent component" => [".."];
        yield "parent traversal" => ["../escape"];
        yield "traversal inside name" => ["a/../b"];
        yield "path separator" => ["a/b"];
        yield "absolute path" => ["/absolute/escape"];
        yield "windows separator" => ["a\\b"];
        yield "nul byte" => ["bad\0id"];
        yield "single dot component" => ["."];
        yield "whitespace only" => ["   "];
    }

    #[DataProvider("unsafeIdentifiers")]
    public function testRejectsUnsafeSessionIdsBeforeTouchingTheFilesystem(
        string $identifier,
    ): void {
        $root = $this->temporaryDirectory("strands-hardening-root");
        $manager = new FileSessionManager($root);
        $snapshot = $this->snapshot("guard");

        $operations = [
            static function () use ($manager, $identifier, $snapshot): void {
                $manager->saveSnapshot($identifier, "snap-1", $snapshot);
            },
            static function () use ($manager, $identifier): void {
                $manager->listSnapshotIds($identifier);
            },
            static function () use ($manager, $identifier): void {
                $manager->deleteSession($identifier);
            },
            static function () use ($manager, $identifier): void {
                $manager->createSession(new Session($identifier));
            },
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail(
                    sprintf(
                        'Expected session id "%s" to be rejected.',
                        $identifier,
                    ),
                );
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString(
                    "path separators",
                    $exception->getMessage(),
                );
            }
        }

        self::assertSame(
            [],
            array_values(array_diff(scandir($root) ?: [], [".", ".."])),
        );
    }

    #[DataProvider("unsafeIdentifiers")]
    public function testRejectsUnsafeSnapshotIdsBeforeTouchingTheFilesystem(
        string $identifier,
    ): void {
        $root = $this->temporaryDirectory("strands-hardening-root");
        $manager = new FileSessionManager($root);
        $snapshot = $this->snapshot("guard");
        $location = SnapshotLocation::agent("session-ok", "agent-ok");

        $operations = [
            static function () use ($manager, $identifier, $snapshot): void {
                $manager->saveSnapshot("session-ok", $identifier, $snapshot);
            },
            static function () use ($manager, $identifier): void {
                $manager->loadSnapshot("session-ok", $identifier);
            },
            static function () use (
                $manager,
                $location,
                $identifier,
                $snapshot,
            ): void {
                $manager->saveScopedSnapshot(
                    $location,
                    $identifier,
                    $snapshot,
                );
            },
            static function () use ($manager, $location, $identifier): void {
                $manager->loadScopedSnapshot($location, $identifier);
            },
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail(
                    sprintf(
                        'Expected snapshot id "%s" to be rejected.',
                        $identifier,
                    ),
                );
            } catch (\InvalidArgumentException) {
            }
        }

        try {
            $manager->listScopedSnapshotIds(
                new SnapshotLocation("session-ok", $location->scope, ".."),
            );
            self::fail("Expected unsafe scope id to be rejected.");
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(
            [],
            array_values(array_diff(scandir($root) ?: [], [".", ".."])),
        );
    }

    public function testSymlinkedBaseDirectoryIsRejectedAtConstruction(): void
    {
        $external = $this->temporaryDirectory("strands-hardening-external");
        $linkPath =
            sys_get_temp_dir() .
            "/strands-hardening-base-" .
            bin2hex(random_bytes(6));
        $this->temporaryPaths[] = $linkPath;
        self::assertTrue(symlink($external, $linkPath));

        $fingerprint = $this->directoryFingerprint($external);

        try {
            new FileSessionManager($linkPath);
            self::fail("Expected symlinked base directory to be rejected.");
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString(
                "symlink",
                $exception->getMessage(),
            );
        }

        $this->assertSameFingerprint($external, $fingerprint);
    }

    public function testWideStorageDirectoryWarnsAndStoresNewFilesPrivately(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('POSIX file permissions are required.');
        }
        $root = $this->temporaryDirectory('strands-wide-storage');
        self::assertTrue(chmod($root, 0750));
        $warnings = [];
        set_error_handler(static function (int $code, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);
        try {
            $manager = new FileSessionManager($root);
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $warnings);
        self::assertStringContainsString('accessible by group or others (mode 0750)', $warnings[0]);
        $manager->createSession(new Session('private'));
        $path = $root . '/session_private/session.json';
        $snapshot = $this->snapshot('private');
        $manager->saveSnapshot('private', 'latest', $snapshot);
        $snapshotPath = $root . '/private/latest.json';
        $directoryMode = fileperms($root);
        $fileMode = fileperms($path);
        $snapshotMode = fileperms($snapshotPath);
        self::assertIsInt($directoryMode);
        self::assertIsInt($fileMode);
        self::assertIsInt($snapshotMode);
        self::assertSame(0750, $directoryMode & 0777);
        self::assertSame(0600, $fileMode & 0777);
        self::assertSame(0600, $snapshotMode & 0777);
        self::assertSame('private', $manager->readSession('private')?->sessionId);
        self::assertSame($snapshot->toArray(), $manager->loadSnapshot('private', 'latest')?->toArray());
        self::assertSame([], glob(dirname($path) . '/.strands-*.tmp'));
        self::assertSame([], glob(dirname($snapshotPath) . '/.strands-*.tmp'));
    }

    public function testBaseDirectoryReplacedBySymlinkIsRejected(): void
    {
        $root = $this->temporaryDirectory("strands-hardening-root");
        $external = $this->temporaryDirectory("strands-hardening-external");
        file_put_contents($external . "/keep.txt", "sentinel");
        $manager = new FileSessionManager($root);
        $fingerprint = $this->directoryFingerprint($external);

        self::assertTrue(rmdir($root));
        self::assertTrue(symlink($external, $root));

        try {
            $manager->saveSnapshot(
                "session-1",
                "snap-1",
                $this->snapshot("escape"),
            );
            self::fail("Expected replaced base directory to be rejected.");
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString(
                "symlink",
                $exception->getMessage(),
            );
        }

        self::assertTrue(is_link($root));
        $this->assertSameFingerprint($external, $fingerprint);
    }

    public function testReadsAndWritesRefuseSymlinkedFilesInsideRoot(): void
    {
        $root = $this->temporaryDirectory("strands-hardening-root");
        $external = $this->temporaryDirectory("strands-hardening-external");
        file_put_contents($external . "/victim.json", "ORIGINAL");
        $manager = new FileSessionManager($root);
        $manager->createSession(new Session("session-2"));

        self::assertTrue(unlink($root . "/session_session-2/session.json"));
        self::assertTrue(
            symlink(
                $external . "/victim.json",
                $root . "/session_session-2/session.json",
            ),
        );
        self::assertTrue(mkdir($root . "/session-2"));
        self::assertTrue(
            symlink(
                $external . "/victim.json",
                $root . "/session-2/snap-1.json",
            ),
        );
        $fingerprint = $this->directoryFingerprint($external);
        $injected = $this->snapshot("injected");

        $operations = [
            static function () use ($manager, $injected): void {
                $manager->saveSnapshot("session-2", "snap-1", $injected);
            },
            static function () use ($manager): void {
                $manager->loadSnapshot("session-2", "snap-1");
            },
            static function () use ($manager): void {
                $manager->readSession("session-2");
            },
            static function () use ($manager): void {
                $manager->createSession(new Session("session-2"));
            },
        ];

        foreach ($operations as $key => $operation) {
            try {
                $operation();
                self::fail(
                    sprintf("Expected symlink rejection for %s.", $key),
                );
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString(
                    "symlink",
                    $exception->getMessage(),
                );
            }
        }

        self::assertSame(
            "ORIGINAL",
            file_get_contents($external . "/victim.json"),
        );
        $this->assertSameFingerprint($external, $fingerprint);
    }

    public function testSymlinkedSessionDirectoriesNeverTouchExternalDirectory(): void
    {
        $root = $this->temporaryDirectory("strands-hardening-root");
        $external = $this->temporaryDirectory("strands-hardening-external");
        file_put_contents($external . "/keep.txt", "sentinel");
        file_put_contents($external . "/session.json", "PLANTED SESSION");
        file_put_contents($external . "/snap-1.json", "PLANTED SNAPSHOT");
        $manager = new FileSessionManager($root);
        self::assertTrue(symlink($external, $root . "/evil"));
        self::assertTrue(symlink($external, $root . "/session_evil"));
        $fingerprint = $this->directoryFingerprint($external);
        $location = SnapshotLocation::agent("evil", "agent-evil");
        $injected = $this->snapshot("injected");

        $operations = [
            static function () use ($manager): void {
                $manager->createSession(new Session("evil"));
            },
            static function () use ($manager): void {
                $manager->readSession("evil");
            },
            static function () use ($manager, $injected): void {
                $manager->saveSnapshot("evil", "snap-1", $injected);
            },
            static function () use ($manager): void {
                $manager->loadSnapshot("evil", "snap-1");
            },
            static function () use ($manager): void {
                $manager->listSnapshotIds("evil");
            },
            static function () use ($manager): void {
                $manager->createAgent("evil", new SessionAgent("agent-evil"));
            },
            static function () use ($manager): void {
                $manager->listMessages("evil", "agent-evil");
            },
            static function () use ($manager, $location, $injected): void {
                $manager->saveScopedSnapshot($location, "snap-1", $injected);
            },
            static function () use ($manager, $location): void {
                $manager->listScopedSnapshotIds($location);
            },
            static function () use ($manager): void {
                $manager->deleteSession("evil");
            },
        ];

        foreach ($operations as $key => $operation) {
            try {
                $operation();
                self::fail(
                    sprintf("Expected symlink rejection for %s.", $key),
                );
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString(
                    "symlink",
                    $exception->getMessage(),
                );
            }
        }

        self::assertNull($manager->loadScopedSnapshot($location));
        self::assertSame(
            SnapshotManifest::SCHEMA_VERSION,
            $manager->loadManifest($location)->schemaVersion,
        );

        self::assertSame(
            ["evil", "session_evil"],
            array_values(array_diff(scandir($root) ?: [], [".", ".."])),
        );
        self::assertTrue(is_link($root . "/evil"));
        self::assertTrue(is_link($root . "/session_evil"));
        $this->assertSameFingerprint($external, $fingerprint);
    }

    public function testDeleteSessionDoesNotFollowSymlinksToExternalDirectories(): void
    {
        $root = $this->temporaryDirectory("strands-hardening-root");
        $external = $this->temporaryDirectory("strands-hardening-external");
        $externalTwo = $this->temporaryDirectory("strands-hardening-external-2");
        file_put_contents($external . "/keep.txt", "sentinel");
        file_put_contents($external . "/victim.json", "ORIGINAL");
        file_put_contents($externalTwo . "/marker.json", "MARKER");
        $manager = new FileSessionManager($root);
        $manager->createSession(new Session("session-3"));
        $manager->createAgent("session-3", new SessionAgent("agent-1"));
        $manager->createMessage(
            "session-3",
            "agent-1",
            new SessionMessage(Message::assistant("hi"), 1),
        );
        $manager->saveSnapshot("session-3", "snap-1", $this->snapshot("keep"));
        $manager->saveScopedSnapshot(
            SnapshotLocation::agent("session-3", "agent-1"),
            "snap-1",
            $this->snapshot("keep"),
        );
        $manager->createMultiAgent("session-3", new class {
            public string $id = "graph-1";

            /** @var array<string, mixed> */
            public array $state = ["type" => "graph", "step" => 1];

            /** @return array<string, mixed> */
            public function serializeState(): array
            {
                return $this->state;
            }
        });

        self::assertTrue(
            unlink(
                $root .
                "/session_session-3/agents/agent_agent-1/messages/message_1.json",
            ),
        );
        self::assertTrue(
            rmdir(
                $root .
                "/session_session-3/agents/agent_agent-1/messages",
            ),
        );
        self::assertTrue(
            symlink(
                $externalTwo,
                $root .
                "/session_session-3/agents/agent_agent-1/messages",
            ),
        );
        self::assertTrue(
            symlink(
                $external . "/victim.json",
                $root . "/session-3/snap-2.json",
            ),
        );
        self::assertTrue(
            symlink(
                $externalTwo . "/marker.json",
                $root . "/session_session-3/multi_agents/link.json",
            ),
        );

        $manager->deleteSession("session-3");

        self::assertSame("sentinel", file_get_contents($external . "/keep.txt"));
        self::assertSame("ORIGINAL", file_get_contents($external . "/victim.json"));
        self::assertSame("MARKER", file_get_contents($externalTwo . "/marker.json"));
        self::assertSame(
            ["keep.txt", "victim.json"],
            array_values(array_diff(scandir($external) ?: [], [".", ".."])),
        );
        self::assertSame(
            ["marker.json"],
            array_values(array_diff(scandir($externalTwo) ?: [], [".", ".."])),
        );
        self::assertSame(
            [],
            array_values(array_diff(scandir($root) ?: [], [".", ".."])),
        );
    }

    public function testCreatesMissingParentsAndMaintainsCrudThroughContainedPaths(): void
    {
        $root = $this->temporaryDirectory("strands-hardening-root");
        $base = $root . "/nested/deeper/sessions";
        $manager = new FileSessionManager($base);
        $location = SnapshotLocation::agent("session-ok", "agent-ok");
        $snapshot = $this->snapshot("roundtrip");

        $manager->createSession(new Session("session-ok"));
        $manager->createAgent("session-ok", new SessionAgent("agent-ok"));
        $manager->createMessage(
            "session-ok",
            "agent-ok",
            new SessionMessage(Message::assistant("one"), 1),
        );
        $manager->saveSnapshot("session-ok", "snap-001", $snapshot);
        $manager->saveScopedSnapshot($location, "002", $snapshot);
        $manager->saveScopedSnapshot($location, "latest", $snapshot, true);
        $manager->saveManifest(
            $location,
            new SnapshotManifest(updatedAt: "2024-01-08T00:00:00.000000Z"),
        );

        self::assertSame("session-ok", $manager->readSession("session-ok")?->sessionId);
        self::assertInstanceOf(SessionAgent::class, $manager->readAgent("session-ok", "agent-ok"));
        self::assertSame(
            [1],
            array_map(
                static fn(SessionMessage $message): int => $message->messageId,
                $manager->listMessages("session-ok", "agent-ok"),
            ),
        );
        self::assertSame($snapshot->toArray(), $manager->loadSnapshot("session-ok", "snap-001")?->toArray());
        self::assertSame("snap-001", $manager->listSnapshotIds("session-ok")[0]);
        $expectedScopedSnapshot = Snapshot::fromArray($snapshot->toStorageArray())->toArray();
        self::assertSame(
            $expectedScopedSnapshot,
            $manager->loadScopedSnapshot($location, "002")?->toArray(),
        );
        self::assertSame($expectedScopedSnapshot, $manager->loadScopedSnapshot($location)?->toArray());
        self::assertSame(["002"], $manager->listScopedSnapshotIds($location, limit: 1, startAfter: "001"));
        self::assertSame(
            "2024-01-08T00:00:00.000000Z",
            $manager->loadManifest($location)->updatedAt,
        );
        self::assertSame(
            ["type" => "graph", "step" => 7],
            self::multiAgentStateAfterUpdate($manager, "session-ok"),
        );

        $manager->deleteSession("session-ok");

        self::assertNull($manager->readSession("session-ok"));
        self::assertSame(
            [],
            array_values(array_diff(scandir($base) ?: [], [".", ".."])),
        );
    }

    /** @return array<string, mixed> */
    private static function multiAgentStateAfterUpdate(
        FileSessionManager $manager,
        string $sessionId,
    ): array {
        $manager->createMultiAgent($sessionId, new class {
            public string $id = "graph-1";

            /** @var array<string, mixed> */
            public array $state = ["type" => "graph", "step" => 1];

            /** @return array<string, mixed> */
            public function serializeState(): array
            {
                return $this->state;
            }
        });

        $updated = new class {
            public string $id = "graph-1";

            /** @var array<string, mixed> */
            public array $state = ["type" => "graph", "step" => 7];

            /** @return array<string, mixed> */
            public function serializeState(): array
            {
                return $this->state;
            }
        };
        $manager->updateMultiAgent($sessionId, $updated);

        return $manager->readMultiAgent($sessionId, "graph-1") ?? [];
    }

    /** @return array<string, string> */
    private function directoryFingerprint(string $directory): array
    {
        self::assertTrue(is_dir($directory), $directory);
        $fingerprint = [];
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === "." || $entry === "..") {
                continue;
            }

            $path = $directory . "/" . $entry;
            if (is_link($path)) {
                $fingerprint[$entry] = "link";

                continue;
            }

            if (is_dir($path)) {
                $fingerprint[$entry] = "directory";

                continue;
            }

            $contents = file_get_contents($path);
            self::assertNotFalse($contents, $path);
            $fingerprint[$entry] = $contents;
        }
        ksort($fingerprint);

        return $fingerprint;
    }

    /** @param array<string, string> $fingerprint */
    private function assertSameFingerprint(
        string $directory,
        array $fingerprint,
    ): void {
        self::assertSame(
            $fingerprint,
            $this->directoryFingerprint($directory),
        );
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

    private function temporaryDirectory(string $prefix): string
    {
        $directory =
            sys_get_temp_dir() .
            "/" .
            $prefix .
            "-" .
            bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700), $directory);
        $this->temporaryPaths[] = $directory;

        return $directory;
    }

    private function removeEntry(string $entry): void
    {
        if (!is_link($entry) && is_dir($entry)) {
            foreach (scandir($entry) ?: [] as $child) {
                if ($child === "." || $child === "..") {
                    continue;
                }

                $this->removeEntry($entry . "/" . $child);
            }

            @rmdir($entry);

            return;
        }

        @unlink($entry);
    }
}
