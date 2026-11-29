<?php

declare(strict_types=1);

namespace Strands\Session;

use Closure;
use Strands\Agent\Agent;
use Strands\Agent\Snapshot;
use Strands\Bidi\Agent\LocalBidiAgent;
use Strands\ContextManager\Archive;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AgentInitializedEvent;
use Strands\Hooks\HookRegistry;
use Strands\Hooks\MessageAddedEvent;
use Strands\Messages\Message;
use Strands\MultiAgent\Graph;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentOrchestrator;
use Strands\MultiAgent\MultiAgentPlugin;
use Strands\MultiAgent\MultiAgentSnapshot;
use Strands\MultiAgent\Swarm;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\NamespacedStorage;
use Strands\Storage\Storage;
use Strands\Support\Identifier;
use Strands\Support\Json;
use Strands\Types\SnapshotException;

final class SnapshotSessionManager implements LifecycleSessionManager, MultiAgentPlugin
{
    /** Stable plugin name under which this manager registers on an orchestrator. */
    public const PLUGIN_NAME = "snapshot_session";

    private ?Storage $storage;

    /** Raw storage for context archives outside the session namespace. */
    private ?Storage $rawStorage = null;

    /** Archive captured from the agent's context manager, used for delete-time cleanup. */
    private ?Archive $agentArchive = null;

    /** @var Closure(Agent): bool|null */
    private readonly ?Closure $snapshotTrigger;
    /** @var \WeakMap<Agent|LocalBidiAgent, array{load: bool, save: bool}> */
    private \WeakMap $agents;

    /** @var array<string, Graph|Swarm> Orchestrators initialized with this manager, by id. */
    private array $multiAgentOrchestrators = [];

    /** @var array<string, true> Orchestrator ids restored this process, keyed by id. */
    private array $multiAgentRestoredIds = [];

    /**
     * @param callable(Agent): bool|null $snapshotTrigger
     */
    public function __construct(
        private readonly string $sessionId = 'default-session',
        Storage|string|null $storage = null,
        private readonly SaveLatestStrategy $saveLatestOn = SaveLatestStrategy::Invocation,
        ?callable $snapshotTrigger = null,
        private readonly MultiAgentSaveLatestStrategy $multiAgentSaveLatestOn = MultiAgentSaveLatestStrategy::Node,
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

    public function initializeSession(Agent|LocalBidiAgent $agent, bool $autoLoad = true, bool $autoSave = true): void
    {
        if ($this->storage === null) {
            $storage = $agent->storage();
            $this->rawStorage = $storage;
            $this->storage = $storage instanceof NamespacedStorage ? $storage : $storage->namespace('session');
        }
        $this->agents[$agent] = ['load' => $autoLoad, 'save' => $autoSave];
    }

    public function saveLatestOn(): SaveLatestStrategy
    {
        return $this->saveLatestOn;
    }

    public function registerHooks(HookRegistry $registry): void
    {
        $registry->add(AgentInitializedEvent::class, function (object $event): void {
            if (!$event instanceof AgentInitializedEvent) {
                return;
            }
            // Captured here rather than in initializeSession, which runs before the
            // context manager plugin has created its archive (upstream captures it at the
            // same point, inside its initialize hook).
            $this->agentArchive = $event->agent->contextManager()?->archive();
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
                $snapshot = $this->includeArchiveData($event->agent, $event->agent->takeSnapshot());
                $data = $this->encode($snapshot);
                $this->resolvedStorage()->write($this->key($event->agent->id(), Identifier::uuid7()), $data);
                $this->resolvedStorage()->write($this->key($event->agent->id()), $data);
            } elseif ($triggerFailed || $this->saveLatestOn !== SaveLatestStrategy::Trigger) {
                $this->saveSnapshot($event->agent, true);
            }
        });
    }

    public function saveSnapshot(Agent|LocalBidiAgent $agent, bool $isLatest = false): ?string
    {
        $snapshotId = $isLatest ? null : Identifier::uuid7();
        $snapshot = $agent->takeSnapshot();
        if ($agent instanceof Agent) {
            $snapshot = $this->includeArchiveData($agent, $snapshot);
        }
        $this->resolvedStorage()->write($this->key($agent->id(), $snapshotId), $this->encode($snapshot));

        return $snapshotId;
    }

    public function restoreSnapshot(Agent|LocalBidiAgent $agent, ?string $snapshotId = null): bool
    {
        $data = $this->resolvedStorage()->read($this->key($agent->id(), $snapshotId));
        if ($data === null) {
            return false;
        }
        $snapshot = $this->decode($data);
        $agent->loadSnapshot($snapshot);
        if ($agent instanceof Agent) {
            $this->restoreArchiveData($agent, $snapshot);
        }

        return true;
    }

    /** @return list<string> */
    public function listSnapshotIds(Agent|LocalBidiAgent|string $agent, ?int $limit = null, ?string $startAfter = null): array
    {
        if ($startAfter !== null) {
            $this->validateSnapshotId($startAfter);
        }
        if ($limit !== null && $limit <= 0) {
            return [];
        }
        $agentId = is_string($agent) ? $agent : $agent->id();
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
        if ($snapshot->scope === Snapshot::SCOPE_MULTI_AGENT) {
            return $this->saveMultiAgentScope($snapshot, $snapshotId);
        }
        $agentId = $this->onlyAgentId();
        $id = $snapshotId === '__latest__' ? null : ($snapshotId ?? Identifier::uuid7());
        $this->resolvedStorage()->write($this->key($agentId, $id), $this->encode($snapshot));

        return $id ?? '__latest__';
    }

    public function load(string $sessionId, string $snapshotId): Snapshot
    {
        $this->assertSession($sessionId);
        if ($this->usesMultiAgentScope()) {
            if ($snapshotId !== '__latest__') {
                throw new \InvalidArgumentException(
                    'Multi-agent snapshots are latest-only; there is no immutable history to load.',
                );
            }
            $data = $this->resolvedStorage()->read(
                $this->multiAgentKey($this->onlyMultiAgentId()),
            );
            if ($data === null) {
                throw new SnapshotException('Requested session snapshot does not exist.');
            }

            return $this->decode($data);
        }
        $data = $this->resolvedStorage()->read($this->key($this->onlyAgentId(), $snapshotId === '__latest__' ? null : $snapshotId));
        if ($data === null) {
            throw new SnapshotException('Requested session snapshot does not exist.');
        }

        return $this->decode($data);
    }

    public function loadLatest(string $sessionId): ?Snapshot
    {
        $this->assertSession($sessionId);
        if ($this->usesMultiAgentScope()) {
            $data = $this->resolvedStorage()->read(
                $this->multiAgentKey($this->onlyMultiAgentId()),
            );
            return $data === null ? null : $this->decode($data);
        }
        $data = $this->resolvedStorage()->read($this->key($this->onlyAgentId()));
        return $data === null ? null : $this->decode($data);
    }

    /** @return list<string> */
    public function list(string $sessionId): array
    {
        $this->assertSession($sessionId);
        if ($this->usesMultiAgentScope()) {
            // Orchestrators are latest-only: no immutable history to list.
            return [];
        }
        return array_reverse($this->listSnapshotIds($this->onlyAgentId()));
    }

    public function delete(string $sessionId): void
    {
        $this->assertSession($sessionId);
        foreach ($this->resolvedStorage()->list($this->sessionId . '/') as $key) {
            $this->resolvedStorage()->delete($key);
        }
        $this->deleteArchiveData();
    }

    public function deleteSession(): void
    {
        $this->delete($this->sessionId);
    }

    // -- Multi-agent persistence (Graph/Swarm, upstream 5d5ffd2b) --

    public function name(): string
    {
        return self::PLUGIN_NAME;
    }

    /**
     * Wire orchestrator snapshot persistence at init.
     *
     * An orchestrator has no agent to lazily resolve storage from, so storage must be
     * provided in the constructor. Mirrors upstream `_init_multi_agent`.
     */
    public function initializeMultiAgent(MultiAgentOrchestrator $orchestrator): void
    {
        if (!$orchestrator instanceof Graph && !$orchestrator instanceof Swarm) {
            throw new \InvalidArgumentException(
                'Snapshot session persistence supports Graph and Swarm orchestrators.',
            );
        }

        if ($this->storage === null) {
            throw new \RuntimeException(
                'SnapshotSessionManager requires a storage backend for multi-agent orchestrators. '
                . 'Provide storage in the constructor.',
            );
        }

        $this->multiAgentOrchestrators[$orchestrator->id()] = $orchestrator;
    }

    /**
     * Lifecycle hooks this manager contributes to an orchestrator.
     *
     * The before-invocation hook restores the orchestrator's persisted state lazily, once
     * per orchestrator; the node-stop hook (registered under the default "node" strategy)
     * saves after each node; the after-invocation hook always saves when the invocation
     * ends. Mirrors upstream `_init_multi_agent` hook registration.
     *
     * @return array<string, callable(MultiAgentEvent): void>
     */
    public function hooks(): array
    {
        $hooks = [
            'multiAgentBeforeInvocation' => function (MultiAgentEvent $event): void {
                $orchestrator = $this->eventOrchestrator($event);
                if (
                    $orchestrator === null ||
                    isset($this->multiAgentRestoredIds[$orchestrator->id()])
                ) {
                    return;
                }

                // Restore runs once per orchestrator, lazily on its first invocation,
                // rather than on every invocation.
                $this->multiAgentRestoredIds[$orchestrator->id()] = true;
                $this->restoreMultiAgentSnapshot($orchestrator);
            },
            'multiAgentAfterInvocation' => function (MultiAgentEvent $event): void {
                $orchestrator = $this->eventOrchestrator($event);
                if ($orchestrator !== null) {
                    $this->saveMultiAgentSnapshot($orchestrator);
                }
            },
        ];

        if ($this->multiAgentSaveLatestOn === MultiAgentSaveLatestStrategy::Node) {
            $hooks['multiAgentNodeStop'] = function (MultiAgentEvent $event): void {
                $orchestrator = $this->eventOrchestrator($event);
                if ($orchestrator !== null) {
                    $this->saveMultiAgentSnapshot($orchestrator);
                }
            };
        }

        return $hooks;
    }

    /**
     * Capture the orchestrator and overwrite its `snapshot_latest`.
     *
     * The public multi-agent counterpart of {@see saveSnapshot()}, mirroring upstream
     * `_save_multi_agent_latest`.
     */
    public function saveMultiAgentSnapshot(Graph|Swarm $orchestrator): void
    {
        $snapshot = MultiAgentSnapshot::takeSnapshot($orchestrator);
        $snapshot = $this->includeMultiAgentArchiveData($orchestrator, $snapshot);
        $this->resolvedStorage()->write(
            $this->multiAgentKey($orchestrator->id()),
            $this->encode($snapshot),
        );
    }

    /**
     * Load an orchestrator's latest snapshot into it. Returns false if none exists.
     *
     * The public multi-agent counterpart of {@see restoreSnapshot()}, mirroring upstream
     * `_restore_multi_agent`.
     */
    public function restoreMultiAgentSnapshot(Graph|Swarm $orchestrator): bool
    {
        $data = $this->resolvedStorage()->read(
            $this->multiAgentKey($orchestrator->id()),
        );
        if ($data === null) {
            return false;
        }

        $snapshot = $this->decode($data);
        MultiAgentSnapshot::loadSnapshot($orchestrator, $snapshot);
        $this->restoreMultiAgentArchiveData($orchestrator, $snapshot);

        return true;
    }

    /**
     * Persist a multi-agent-scope snapshot through the shared SessionManager API.
     *
     * Orchestrators are latest-only, so the snapshot is always written to
     * `snapshot_latest` under the orchestrator id embedded in the snapshot data.
     */
    private function saveMultiAgentScope(
        Snapshot $snapshot,
        ?string $snapshotId,
    ): string {
        if ($snapshotId !== null && $snapshotId !== '__latest__') {
            throw new \InvalidArgumentException(
                'Multi-agent snapshots are latest-only; there is no immutable history to write.',
            );
        }

        $this->resolvedStorage()->write(
            $this->multiAgentKey($this->multiAgentSnapshotOrchestratorId($snapshot)),
            $this->encode($snapshot),
        );

        return '__latest__';
    }

    /**
     * Include member-agent archive data in a multi-agent snapshot during save.
     *
     * Mirrors the agent-side inline/external split: a member with durable archive storage
     * contributes only a lightweight external reference, and a member with an ephemeral
     * archive contributes its entries inline under its member id. Errors from takeSnapshot
     * propagate so a snapshot is never persisted missing archive data.
     */
    private function includeMultiAgentArchiveData(
        Graph|Swarm $orchestrator,
        Snapshot $snapshot,
    ): Snapshot {
        $inlineEntries = [];
        $durableType = null;
        foreach ($this->orchestratorMembers($orchestrator) as $memberId => $member) {
            if (!$member instanceof Agent) {
                continue;
            }

            $contextManager = $member->contextManager();
            if ($contextManager === null) {
                continue;
            }

            $archive = $contextManager->archive();
            if ($archive === null) {
                continue;
            }

            if ($contextManager->archiveIsDurable()) {
                $durableType ??= $archive->storageTypeName();
                continue;
            }

            $memberEntries = $archive->takeSnapshot();
            if ($memberEntries !== []) {
                $inlineEntries[$memberId] = $memberEntries;
            }
        }

        if ($inlineEntries !== []) {
            return $snapshot->withAppData([
                ...$snapshot->appData,
                'archive' => [
                    'location' => 'inline',
                    'entries' => $inlineEntries,
                ],
            ]);
        }

        if ($durableType !== null) {
            return $snapshot->withAppData([
                ...$snapshot->appData,
                'archive' => [
                    'location' => 'external',
                    'storage_type' => $durableType,
                ],
            ]);
        }

        return $snapshot;
    }

    /**
     * Restore member-agent archive data from a multi-agent snapshot.
     *
     * Storage errors are swallowed so an archive failure never prevents session restore,
     * mirroring the agent-side restore semantics.
     */
    private function restoreMultiAgentArchiveData(
        Graph|Swarm $orchestrator,
        Snapshot $snapshot,
    ): void {
        $archiveData = $snapshot->appData['archive'] ?? $snapshot->appData['stash'] ?? null;
        if (!is_array($archiveData) || ($archiveData['location'] ?? null) !== 'inline') {
            return;
        }

        $entries = $archiveData['entries'] ?? null;
        if (!is_array($entries)) {
            return;
        }

        $members = $this->orchestratorMembers($orchestrator);
        foreach ($entries as $memberId => $memberEntries) {
            if (
                !is_string($memberId) ||
                !is_array($memberEntries) ||
                !isset($members[$memberId])
            ) {
                continue;
            }

            $member = $members[$memberId];
            if (!$member instanceof Agent) {
                continue;
            }

            $archive = $member->contextManager()?->archive();
            if ($archive === null) {
                continue;
            }

            try {
                $archive->loadSnapshot($memberEntries);
            } catch (\Throwable) {
                // Keep session restore working through an archive failure.
            }
        }
    }

    /** @return array<string, Agent|MultiAgentOrchestrator> */
    private function orchestratorMembers(Graph|Swarm $orchestrator): array
    {
        return $orchestrator instanceof Graph
            ? $orchestrator->nodes()
            : $orchestrator->agents();
    }

    private function eventOrchestrator(MultiAgentEvent $event): Graph|Swarm|null
    {
        if ($event->source instanceof Graph || $event->source instanceof Swarm) {
            return $event->source;
        }

        return null;
    }

    /**
     * Whether this manager serves a multi-agent scope rather than registered agents.
     */
    private function usesMultiAgentScope(): bool
    {
        return count($this->agents) === 0 && $this->multiAgentOrchestrators !== [];
    }

    private function onlyMultiAgentId(): string
    {
        if (count($this->multiAgentOrchestrators) !== 1) {
            throw new \LogicException(
                'Use orchestrator-scoped snapshot methods when a session manager is shared by multiple orchestrators.',
            );
        }

        return (string) array_key_first($this->multiAgentOrchestrators);
    }

    private function multiAgentSnapshotOrchestratorId(Snapshot $snapshot): string
    {
        $data = $snapshot->data();
        $orchestratorId =
            $data['orchestratorId'] ?? ($data['orchestrator_id'] ?? null);
        if (!is_string($orchestratorId) || $orchestratorId === '') {
            throw new SnapshotException(
                'Multi-agent snapshot data must carry an orchestrator id.',
            );
        }

        return $orchestratorId;
    }

    private function resolvedStorage(): Storage
    {
        return $this->storage ?? throw new \LogicException('Snapshot session storage has not been initialized.');
    }

    /**
     * Include context-manager archive data in a snapshot during save.
     *
     * If the archive storage is durable, writes a lightweight external reference.
     * If ephemeral (e.g. InMemoryStorage), serializes all entries inline. Errors from
     * takeSnapshot propagate so a snapshot carrying [ref: ...] placeholders is never
     * persisted missing its archive data.
     */
    private function includeArchiveData(Agent $agent, Snapshot $snapshot): Snapshot
    {
        $contextManager = $agent->contextManager();
        if ($contextManager === null) {
            return $snapshot;
        }
        $archive = $contextManager->archive();
        if ($archive === null) {
            return $snapshot;
        }

        if ($contextManager->archiveIsDurable()) {
            return $snapshot->withAppData([...$snapshot->appData, 'archive' => [
                'location' => 'external',
                'storage_type' => $archive->storageTypeName(),
            ]]);
        }

        $entries = $archive->takeSnapshot();
        if ($entries === []) {
            return $snapshot;
        }

        return $snapshot->withAppData([...$snapshot->appData, 'archive' => [
            'location' => 'inline',
            'entries' => $entries,
        ]]);
    }

    /**
     * Restore context-manager archive data from a snapshot.
     *
     * Storage errors are swallowed so an archive failure never prevents session restore.
     * An 'external' location means the archive data lives outside the snapshot in durable
     * storage and needs no restore; the archive storage type is expected to agree with the
     * type recorded at snapshot time (upstream logs a type-mismatch warning, which this
     * session layer has no logger for).
     */
    private function restoreArchiveData(Agent $agent, Snapshot $snapshot): void
    {
        // Older snapshots can hold the only copy of the original content under the legacy key.
        $archiveData = $snapshot->appData['archive'] ?? $snapshot->appData['stash'] ?? null;
        if (!is_array($archiveData)) {
            return;
        }
        $archive = $agent->contextManager()?->archive();
        if ($archive === null) {
            return;
        }

        $location = $archiveData['location'] ?? null;
        if ($location === 'inline') {
            $entries = $archiveData['entries'] ?? null;
            if (is_array($entries)) {
                try {
                    $archive->loadSnapshot($entries);
                } catch (\Throwable) {
                    // Keep session restore working through an archive failure.
                }
            }
        }
    }

    /**
     * Delete all archive data during session deletion.
     *
     * When the manager was never initialized (no agent attached), falls back to deleting
     * the context/<session_id>/ prefix directly on the base storage so archive data is not
     * orphaned. This assumes the archive shares the same storage backend as the session
     * manager; if the archive was configured with a separate storage, the fallback will not
     * find its data. Storage errors are swallowed so a archive failure never prevents
     * session deletion.
     */
    private function deleteArchiveData(): void
    {
        try {
            if ($this->agentArchive !== null) {
                $this->agentArchive->clearSession();
            } elseif ($this->rawStorage !== null) {
                $prefix = 'context/' . $this->sessionId . '/';
                foreach ($this->rawStorage->list($prefix) as $key) {
                    $this->rawStorage->delete($key);
                }
            }
        } catch (\Throwable) {
            // An archive failure never prevents session deletion.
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

    /**
     * Storage key for an orchestrator's `snapshot_latest`.
     *
     * Mirrors upstream `_multi_agent_latest_key`: byte-identical on-disk layout under the
     * shared "session" namespace, scoped to `scopes/multiAgent/`. Orchestrators are
     * latest-only, so there is no immutable-history key.
     */
    private function multiAgentKey(string $orchestratorId): string
    {
        return $this->sessionId
            . '/scopes/multiAgent/'
            . Identifier::validate($orchestratorId)
            . '/snapshots/snapshot_latest.json';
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
        // The conversation-manager class rides inside data for agent-scope snapshots
        // (the legacy storage shape); a multi-agent snapshot's data is the orchestrator
        // envelope and must not be extended.
        if ($snapshot->scope === Snapshot::SCOPE_AGENT) {
            $data['data']['conversation_manager_class'] = $snapshot->conversationManagerClass;
        }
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
