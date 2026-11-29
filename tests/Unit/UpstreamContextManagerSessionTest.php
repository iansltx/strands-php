<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\ContextManager\Archive;
use Strands\ContextManager\ArchiveConfig;
use Strands\ContextManager\ContextManager;
use Strands\ContextManager\ContextManagerConfig;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\RetrievalTool;
use Strands\Storage\AbstractStorage;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Support\Json;
use Strands\Session\SnapshotSessionManager;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class UpstreamContextManagerSessionTest extends TestCase
{
    private ?string $durableDir = null;

    protected function tearDown(): void
    {
        if ($this->durableDir !== null) {
            $this->removeDirectory($this->durableDir);
            $this->durableDir = null;
        }
    }

    #[DataProvider('inlineArchiveFormats')]
    public function testEphemeralArchiveEntriesPersistInlineAndRestoreAcrossAgents(bool $legacy): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('default-session', $storage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            storage: $storage,
            sessionManager: $manager,
            contextManager: 'auto',
        ));
        self::assertNotNull($agent->toolRegistry()->get(RetrievalTool::NAME));

        $agent->invoke('remember me');
        $stash = $agent->contextManager()?->archive();
        self::assertNotNull($stash);
        $expected = $stash->takeSnapshot();
        self::assertNotSame([], $expected);

        $snapshotData = $this->decodedLatestSnapshot($storage);
        $appData = $snapshotData['appData'];
        self::assertIsArray($appData);
        self::assertArrayNotHasKey('stash', $appData);
        $stashData = $appData['archive'] ?? null;
        self::assertIsArray($stashData);
        self::assertSame('inline', $stashData['location'] ?? null);
        self::assertSame($expected, $stashData['entries'] ?? null);
        if ($legacy) {
            $appData['stash'] = $stashData;
            unset($appData['archive']);
            $snapshotData['appData'] = $appData;
            $storage->write('session/default-session/scopes/agent/agent/snapshots/snapshot_latest.json', Json::encode($snapshotData));
        }

        // Simulate a process restart losing ephemeral data, then confirm the restore
        // resurrects the stash entries from the snapshot.
        $stash->clear();
        self::assertSame([], $stash->list());

        $restored = new Agent(new AgentConfig(
            new ScriptedModel([]),
            storage: $storage,
            sessionManager: $manager,
            contextManager: 'auto',
        ));
        $restoredStash = $restored->contextManager()?->archive();
        self::assertNotNull($restoredStash);
        self::assertSame($expected, $restoredStash->takeSnapshot());
        self::assertCount(2, $restored->messages());
        self::assertSame($agent->messages()[0]->trackingId, $restored->messages()[0]->trackingId);
        self::assertSame('remember me', $restored->messages()[0]->text());
    }

    /** @return iterable<string, array{bool}> */
    public static function inlineArchiveFormats(): iterable
    {
        yield 'archive key' => [false];
        yield 'legacy stash key' => [true];
    }

    public function testArchiveConfigurationTakesPrecedenceAndStrategiesShareTheSameEntryPoint(): void
    {
        $root = new InMemoryStorage();
        $storage = $root->namespace('shared');
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            contextManager: new ContextManagerConfig(stash: false, archive: new ArchiveConfig(storage: $storage, retrievalTool: false)),
        ));
        $manager = $agent->contextManager();
        self::assertInstanceOf(ContextManager::class, $manager);
        $archive = $manager->archive();
        self::assertInstanceOf(Archive::class, $archive);
        self::assertSame($archive, $manager->stash());
        self::assertFalse($manager->archiveIsDurable());
        self::assertNull($agent->toolRegistry()->get(RetrievalTool::NAME));
        $archive->store('first', 0, '{"text":"preserved"}');
        self::assertSame('{"text":"preserved"}', $root->read('shared/first_0'));
        self::assertSame(['first_0'], $archive->list('first'));

        $state = new ContextState([], $agent, 0.0, archive: $archive);
        self::assertSame($archive, $state->stash);
        $copy = clone $state;
        $copy->stash = null;
        self::assertNull($copy->archive);
        self::assertSame($archive, $state->archive);
    }

    public function testDeleteRemovesSnapshotAndStashData(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('default-session', $storage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            storage: $storage,
            sessionManager: $manager,
            contextManager: 'auto',
        ));
        $agent->invoke('remember me');
        self::assertNotSame([], $storage->list('context/default-session/'));

        $manager->delete('default-session');

        self::assertSame([], $storage->list());
    }

    public function testDeleteFallsBackToRawStorageWhenNoAgentWasAttached(): void
    {
        $storage = new InMemoryStorage();
        $storage->write('context/other-session/scopes/agent/agent/entry_0', '{"text":"orphaned"}');
        $storage->write('context/other-session/scopes/agent/other/entry_0', '{"text":"orphaned"}');
        $storage->write('context/unrelated-session/key', '{"text":"keep"}');
        $manager = new SnapshotSessionManager('other-session', $storage);

        $manager->delete('other-session');

        self::assertSame(['context/unrelated-session/key'], $storage->list('context/'));
    }

    public function testDurableStashWritesAnExternalMarkerOnly(): void
    {
        $dir = sys_get_temp_dir() . '/strands-cm-session-' . bin2hex(random_bytes(4));
        $this->durableDir = $dir;
        $agentStorage = new LocalFileStorage($dir);
        $sessionStorage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('default-session', $sessionStorage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            storage: $agentStorage,
            sessionManager: $manager,
            contextManager: 'auto',
        ));
        self::assertTrue($agent->contextManager()?->stashIsDurable());

        $agent->invoke('remember me');

        $snapshotData = $this->decodedLatestSnapshot($sessionStorage);
        $appData = $snapshotData['appData'];
        self::assertIsArray($appData);
        $stashData = $appData['archive'] ?? null;
        self::assertIsArray($stashData);
        self::assertSame('external', $stashData['location'] ?? null);
        self::assertSame('LocalFileStorage', $stashData['storage_type'] ?? null);
        self::assertArrayNotHasKey('entries', $stashData);
    }

    public function testMissingStashLeavesNoStashKeyInSnapshots(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('default-session', $storage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            storage: $storage,
            sessionManager: $manager,
            contextManager: false,
        ));

        $agent->invoke('remember me');

        $snapshotData = $this->decodedLatestSnapshot($storage);
        $appData = $snapshotData['appData'];
        self::assertIsArray($appData);
        self::assertArrayNotHasKey('archive', $appData);
        self::assertNull($agent->contextManager());
    }

    public function testInlineRestoreFailureIsSwallowed(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('default-session', $storage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            storage: $storage,
            sessionManager: $manager,
            contextManager: 'auto',
        ));
        $agent->invoke('remember me');

        // The restoring agent's stash storage rejects every write; the inline stash
        // restore fails for each entry and must not break the session restore.
        $restored = new Agent(new AgentConfig(
            new ScriptedModel([]),
            storage: $this->failingWriteStorage(),
            sessionManager: $manager,
            contextManager: 'auto',
        ));

        self::assertCount(2, $restored->messages());
        $restoredStash = $restored->contextManager()?->stash();
        self::assertNotNull($restoredStash);
        self::assertSame([], $restoredStash->list());
    }

    public function testStashExplicitStorageIsStillCleanedByTheSessionManager(): void
    {
        $agentStorage = new InMemoryStorage();
        $sessionStorage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('default-session', $sessionStorage);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            storage: $agentStorage,
            sessionManager: $manager,
            contextManager: 'auto',
        ));
        $agent->invoke('remember me');
        self::assertNotSame([], $sessionStorage->list('session/default-session/'));

        // Deleting the session also clears the stash data that lives on the agent's
        // (separate) storage backend.
        $manager->delete('default-session');
        self::assertSame([], $agentStorage->list('context/'));
        self::assertSame([], $sessionStorage->list());
    }

    /** @return array<string, mixed> */
    private function decodedLatestSnapshot(InMemoryStorage $storage): array
    {
        $raw = $storage->read('session/default-session/scopes/agent/agent/snapshots/snapshot_latest.json');
        self::assertNotNull($raw, 'The latest snapshot file must exist on storage.');
        $decoded = Json::decodeObject($raw);
        self::assertArrayHasKey('appData', $decoded);

        return $decoded;
    }

    private function failingWriteStorage(): AbstractStorage
    {
        return new class extends AbstractStorage {
            public function write(string $key, string $data): void
            {
                throw new \RuntimeException('storage writes are disabled');
            }

            public function read(string $key): ?string
            {
                return null;
            }

            public function delete(string $key): void
            {
            }

            /** @return list<string> */
            public function list(string $query = ''): array
            {
                return [];
            }

            public function isEphemeral(): bool
            {
                return false;
            }
        };
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = scandir($directory);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $directory . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}
