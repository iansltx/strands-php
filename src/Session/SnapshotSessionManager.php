<?php

declare(strict_types=1);

namespace Strands\Session;

use Closure;
use Strands\Agent\Agent;
use Strands\Agent\Snapshot;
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
            $this->storage = $storage instanceof NamespacedStorage ? $storage : $storage->namespace('session');
        }
        $this->agents[$agent] = ['load' => $autoLoad, 'save' => $autoSave];
    }

    public function registerHooks(HookRegistry $registry): void
    {
        $registry->add(AgentInitializedEvent::class, function (object $event): void {
            if ($event instanceof AgentInitializedEvent && ($this->agents[$event->agent]['load'] ?? false)) {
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
                $snapshot = $event->agent->takeSnapshot();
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
        $this->resolvedStorage()->write($this->key($agent->id(), $snapshotId), $this->encode($agent->takeSnapshot()));

        return $snapshotId;
    }

    public function restoreSnapshot(Agent $agent, ?string $snapshotId = null): bool
    {
        $data = $this->resolvedStorage()->read($this->key($agent->id(), $snapshotId));
        if ($data === null) {
            return false;
        }
        $agent->loadSnapshot($this->decode($data));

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
    }

    public function deleteSession(): void
    {
        $this->delete($this->sessionId);
    }

    private function resolvedStorage(): Storage
    {
        return $this->storage ?? throw new \LogicException('Snapshot session storage has not been initialized.');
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
