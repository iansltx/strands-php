<?php

declare(strict_types=1);

namespace Strands\Session;

use Closure;
use Strands\Agent\Agent;
use Strands\Agent\Snapshot;
use Strands\ContextManager\Stash;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AgentInitializedEvent;
use Strands\Hooks\HookRegistry;
use Strands\Hooks\MessageAddedEvent;
use Strands\Messages\Message;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\NamespacedStorage;
use Strands\Storage\Storage;
use Strands\Support\Identifier;
use Strands\Support\Json;
use Strands\Types\SnapshotException;

final class SnapshotSessionManager implements LifecycleSessionManager
{
    private ?Storage $storage;

    /** Raw (pre-namespace) storage, so stash data outside the session namespace stays reachable. */
    private ?Storage $rawStorage = null;

    /** Stash captured from the agent's context manager, used for delete-time cleanup. */
    private ?Stash $agentStash = null;

    /** @var Closure(Agent): bool|null */
    private readonly ?Closure $snapshotTrigger;
    /** @var \WeakMap<Agent, array{load: bool, save: bool}> */
    private \WeakMap $agents;

    /** @param callable(Agent): bool|null $snapshotTrigger */
    public function __construct(
        private readonly string $sessionId = 'default-session',
        Storage|string|null $storage = null,
        private readonly SaveLatestStrategy $saveLatestOn = SaveLatestStrategy::Invocation,
        ?callable $snapshotTrigger = null,
    ) {
        Identifier::validate($sessionId);
        $storage = is_string($storage) ? new LocalFileStorage($storage) : $storage;
        $this->rawStorage = $storage;
        $this->storage = $storage === null ? null : ($storage instanceof NamespacedStorage ? $storage : $storage->namespace('session'));
        $this->snapshotTrigger = $snapshotTrigger === null ? null : Closure::fromCallable($snapshotTrigger);
        $this->agents = new \WeakMap();
    }

    public function sessionId(): string
    {
        return $this->sessionId;
    }

    public function initializeSession(Agent $agent, bool $autoLoad = true, bool $autoSave = true): void
    {
        if ($this->storage === null) {
            $storage = $agent->storage();
            $this->rawStorage = $storage;
            $this->storage = $storage instanceof NamespacedStorage ? $storage : $storage->namespace('session');
        }
        $this->agents[$agent] = ['load' => $autoLoad, 'save' => $autoSave];
    }

    public function registerHooks(HookRegistry $registry): void
    {
        $registry->add(AgentInitializedEvent::class, function (object $event): void {
            if (!$event instanceof AgentInitializedEvent) {
                return;
            }
            // Captured here rather than in initializeSession, which runs before the
            // context manager plugin has created its stash (upstream captures it at the
            // same point, inside its initialize hook).
            $this->agentStash = $event->agent->contextManager()?->stash();
            if (($this->agents[$event->agent]['load'] ?? false)) {
                if ($this->restoreSnapshot($event->agent) && $event->agent->model()->isStateful()) {
                    $event->agent->setMessages([]);
                }
            }
        });
        $registry->add(MessageAddedEvent::class, function (object $event): void {
            if ($event instanceof MessageAddedEvent && $this->saveLatestOn === SaveLatestStrategy::Message && $this->shouldSave($event->agent)) {
                $this->saveSnapshot($event->agent, true);
            }
        });
        $registry->add(AfterInvocationEvent::class, function (object $event): void {
            if (!$event instanceof AfterInvocationEvent || !$this->shouldSave($event->agent)) {
                return;
            }
            $triggered = false;
            $triggerFailed = false;
            if ($this->snapshotTrigger !== null) {
                try {
                    $triggered = ($this->snapshotTrigger)($event->agent);
                } catch (\Throwable) {
                    $triggerFailed = true;
                }
            }
            if ($triggered) {
                // A failed immutable write must not advance the crash-recovery snapshot.
                $snapshot = $this->includeStashData($event->agent, $event->agent->takeSnapshot());
                $data = $this->encode($snapshot);
                $this->resolvedStorage()->write($this->key($event->agent->id(), Identifier::uuid7()), $data);
                $this->resolvedStorage()->write($this->key($event->agent->id()), $data);
            } elseif ($triggerFailed || $this->saveLatestOn !== SaveLatestStrategy::Trigger) {
                $this->saveSnapshot($event->agent, true);
            }
        });
    }

    public function saveSnapshot(Agent $agent, bool $isLatest = false): ?string
    {
        $snapshotId = $isLatest ? null : Identifier::uuid7();
        $snapshot = $this->includeStashData($agent, $agent->takeSnapshot());
        $this->resolvedStorage()->write($this->key($agent->id(), $snapshotId), $this->encode($snapshot));

        return $snapshotId;
    }

    public function restoreSnapshot(Agent $agent, ?string $snapshotId = null): bool
    {
        $data = $this->resolvedStorage()->read($this->key($agent->id(), $snapshotId));
        if ($data === null) {
            return false;
        }
        $snapshot = $this->decode($data);
        $agent->loadSnapshot($snapshot);
        $this->restoreStashData($agent, $snapshot);

        return true;
    }

    /** @return list<string> */
    public function listSnapshotIds(Agent|string $agent, ?int $limit = null, ?string $startAfter = null): array
    {
        if ($startAfter !== null) {
            $this->validateSnapshotId($startAfter);
        }
        if ($limit !== null && $limit <= 0) {
            return [];
        }
        $agentId = $agent instanceof Agent ? $agent->id() : $agent;
        $prefix = $this->prefix($agentId) . 'immutable_history/';
        $ids = [];
        foreach ($this->resolvedStorage()->list($prefix) as $key) {
            if (preg_match('/^snapshot_(.+)\.json$/D', substr($key, strlen($prefix)), $matches) === 1 && Identifier::isUuid7($matches[1])) {
                $ids[] = $matches[1];
            }
        }
        sort($ids, SORT_STRING);
        if ($startAfter !== null) {
            $ids = array_values(array_filter($ids, static fn(string $id): bool => $id > $startAfter));
        }

        return $limit === null ? $ids : array_slice($ids, 0, $limit);
    }

    public function onRedaction(Agent $agent, Message $message): void
    {
        // Rewrite every immutable copy identified by the durable message id.
        foreach ($this->listSnapshotIds($agent) as $id) {
            $key = $this->key($agent->id(), $id);
            $data = $this->resolvedStorage()->read($key);
            if ($data === null) {
                continue;
            }
            $snapshot = $this->decode($data);
            $payload = $snapshot->toArray();
            foreach ($snapshot->messages as $index => $storedMessage) {
                if ($message->trackingId !== null && $storedMessage->trackingId === $message->trackingId) {
                    $payload['messages'][$index] = $message->toArray();
                }
            }
            $this->resolvedStorage()->write($key, $this->encode(Snapshot::fromArray($payload)));
        }
        $this->saveSnapshot($agent, true);
    }

    public function save(string $sessionId, Snapshot $snapshot, ?string $snapshotId = null): string
    {
        $this->assertSession($sessionId);
        $agentId = $this->onlyAgentId();
        $id = $snapshotId === '__latest__' ? null : ($snapshotId ?? Identifier::uuid7());
        $this->resolvedStorage()->write($this->key($agentId, $id), $this->encode($snapshot));

        return $id ?? '__latest__';
    }

    public function load(string $sessionId, string $snapshotId): Snapshot
    {
        $this->assertSession($sessionId);
        $data = $this->resolvedStorage()->read($this->key($this->onlyAgentId(), $snapshotId === '__latest__' ? null : $snapshotId));
        if ($data === null) {
            throw new SnapshotException('Requested session snapshot does not exist.');
        }

        return $this->decode($data);
    }

    public function loadLatest(string $sessionId): ?Snapshot
    {
        $this->assertSession($sessionId);
        $data = $this->resolvedStorage()->read($this->key($this->onlyAgentId()));
        return $data === null ? null : $this->decode($data);
    }

    /** @return list<string> */
    public function list(string $sessionId): array
    {
        $this->assertSession($sessionId);
        return array_reverse($this->listSnapshotIds($this->onlyAgentId()));
    }

    public function delete(string $sessionId): void
    {
        $this->assertSession($sessionId);
        foreach ($this->resolvedStorage()->list($this->sessionId . '/') as $key) {
            $this->resolvedStorage()->delete($key);
        }
        $this->deleteStashData();
    }

    public function deleteSession(): void
    {
        $this->delete($this->sessionId);
    }

    private function resolvedStorage(): Storage
    {
        return $this->storage ?? throw new \LogicException('Snapshot session storage has not been initialized.');
    }

    /**
     * Include context-manager stash data in a snapshot during save.
     *
     * If the stash storage is durable, writes a lightweight external reference.
     * If ephemeral (e.g. InMemoryStorage), serializes all entries inline. Errors from
     * takeSnapshot propagate so a snapshot carrying [ref: ...] placeholders is never
     * persisted missing its stash data.
     */
    private function includeStashData(Agent $agent, Snapshot $snapshot): Snapshot
    {
        $contextManager = $agent->contextManager();
        if ($contextManager === null) {
            return $snapshot;
        }
        $stash = $contextManager->stash();
        if ($stash === null) {
            return $snapshot;
        }

        if ($contextManager->stashIsDurable()) {
            return $snapshot->withAppData([...$snapshot->appData, 'stash' => [
                'location' => 'external',
                'storage_type' => $stash->storageTypeName(),
            ]]);
        }

        $entries = $stash->takeSnapshot();
        if ($entries === []) {
            return $snapshot;
        }

        return $snapshot->withAppData([...$snapshot->appData, 'stash' => [
            'location' => 'inline',
            'entries' => $entries,
        ]]);
    }

    /**
     * Restore context-manager stash data from a snapshot.
     *
     * Storage errors are swallowed so a stash failure never prevents session restore.
     * An 'external' location means the stash data lives outside the snapshot in durable
     * storage and needs no restore; the stash storage type is expected to agree with the
     * type recorded at snapshot time (upstream logs a type-mismatch warning, which this
     * session layer has no logger for).
     */
    private function restoreStashData(Agent $agent, Snapshot $snapshot): void
    {
        $stashData = $snapshot->appData['stash'] ?? null;
        if (!is_array($stashData)) {
            return;
        }
        $stash = $agent->contextManager()?->stash();
        if ($stash === null) {
            return;
        }

        $location = $stashData['location'] ?? null;
        if ($location === 'inline') {
            $entries = $stashData['entries'] ?? null;
            if (is_array($entries)) {
                try {
                    $stash->loadSnapshot($entries);
                } catch (\Throwable) {
                    // Never break session restore over a stash failure.
                }
            }
        }
    }

    /**
     * Delete all stash data during session deletion.
     *
     * When the manager was never initialized (no agent attached), falls back to deleting
     * the context/<session_id>/ prefix directly on the base storage so stash data is not
     * orphaned. This assumes the stash shares the same storage backend as the session
     * manager; if the stash was configured with a separate storage, the fallback will not
     * find its data. Storage errors are swallowed so a stash failure never prevents
     * session deletion.
     */
    private function deleteStashData(): void
    {
        try {
            if ($this->agentStash !== null) {
                $this->agentStash->clear();
                $this->agentStash->clearSession();
            } elseif ($this->rawStorage !== null) {
                $prefix = 'context/' . $this->sessionId . '/';
                foreach ($this->rawStorage->list($prefix) as $key) {
                    $this->rawStorage->delete($key);
                }
            }
        } catch (\Throwable) {
            // A stash failure never prevents session deletion.
        }
    }

    private function shouldSave(Agent $agent): bool
    {
        return $this->agents[$agent]['save'] ?? false;
    }

    private function onlyAgentId(): string
    {
        if (count($this->agents) !== 1) {
            throw new \LogicException('Use agent-scoped snapshot methods when a session manager is shared by multiple agents.');
        }
        foreach ($this->agents as $agent => $_) {
            return $agent->id();
        }
        throw new \LogicException('Session manager has not been initialized with an agent.');
    }

    private function assertSession(string $sessionId): void
    {
        if ($sessionId !== $this->sessionId) {
            throw new \InvalidArgumentException('Session id does not match the snapshot session manager.');
        }
    }

    private function prefix(string $agentId): string
    {
        return $this->sessionId . '/scopes/agent/' . Identifier::validate($agentId) . '/snapshots/';
    }

    private function key(string $agentId, ?string $snapshotId = null): string
    {
        if ($snapshotId !== null) {
            $this->validateSnapshotId($snapshotId);
        }
        return $this->prefix($agentId) . ($snapshotId === null ? 'snapshot_latest.json' : 'immutable_history/snapshot_' . $snapshotId . '.json');
    }

    private function validateSnapshotId(string $snapshotId): void
    {
        if (!Identifier::isUuid7($snapshotId)) {
            throw new \InvalidArgumentException('Snapshot id must be a canonical UUIDv7.');
        }
    }

    private function encode(Snapshot $snapshot): string
    {
        $data = $snapshot->toStorageArray();
        $data['data']['conversation_manager_class'] = $snapshot->conversationManagerClass;
        return Json::encode(SessionCodec::encode($data));
    }

    private function decode(string $data): Snapshot
    {
        try {
            $decoded = SessionCodec::decode(Json::decodeObject($data));
            if (!is_array($decoded)) {
                throw new SnapshotException('Snapshot payload must be an object.');
            }
            return Snapshot::fromArray($decoded);
        } catch (\Throwable $exception) {
            throw new SnapshotException('Invalid stored session snapshot.', 0, $exception);
        }
    }
}
