<?php

declare(strict_types=1);

namespace Strands\Session;

use Closure;
use Strands\Agent\Snapshot;

final readonly class RepositorySessionManager implements IdentifiedSessionManager
{
    private SessionRepository $repository;

    private ?string $sessionId;

    /** @var Closure(): string */
    private Closure $snapshotIdGenerator;

    public function __construct(
        SessionRepository|string $repositoryOrSessionId,
        SessionRepository|callable|null $sessionRepositoryOrSnapshotIdGenerator = null,
        ?callable $snapshotIdGenerator = null,
    ) {
        if (is_string($repositoryOrSessionId)) {
            if (
                !$sessionRepositoryOrSnapshotIdGenerator instanceof
                SessionRepository
            ) {
                throw new \InvalidArgumentException(
                    "RepositorySessionManager requires a SessionRepository when constructed with a session id.",
                );
            }

            $this->sessionId = $repositoryOrSessionId;
            $this->repository = $sessionRepositoryOrSnapshotIdGenerator;
            $this->ensureManagedSession();
            $generator = $snapshotIdGenerator;
        } else {
            $this->sessionId = null;
            $this->repository = $repositoryOrSessionId;
            $generator = is_callable($sessionRepositoryOrSnapshotIdGenerator)
                ? $sessionRepositoryOrSnapshotIdGenerator
                : $snapshotIdGenerator;
        }

        $this->snapshotIdGenerator =
            $generator instanceof Closure
                ? $generator
                : Closure::fromCallable(
                    $generator ??
                        static fn(): string => self::generateSnapshotId(),
                );
    }

    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    public function save(
        string $sessionId,
        Snapshot $snapshot,
        ?string $snapshotId = null,
    ): string {
        $snapshotId ??= ($this->snapshotIdGenerator)();
        $this->repository->saveSnapshot($sessionId, $snapshotId, $snapshot);

        return $snapshotId;
    }

    public function load(string $sessionId, string $snapshotId): Snapshot
    {
        $snapshot = $this->repository->loadSnapshot($sessionId, $snapshotId);
        if (!$snapshot instanceof Snapshot) {
            throw new \RuntimeException(
                sprintf(
                    'Snapshot "%s" does not exist for session "%s".',
                    $snapshotId,
                    $sessionId,
                ),
            );
        }

        return $snapshot;
    }

    public function loadLatest(string $sessionId): ?Snapshot
    {
        $snapshotIds = $this->list($sessionId);
        if ($snapshotIds === []) {
            return null;
        }

        return $this->load($sessionId, $snapshotIds[0]);
    }

    /** @return list<string> */
    public function list(string $sessionId): array
    {
        return array_values($this->repository->listSnapshotIds($sessionId));
    }

    public function delete(string $sessionId): void
    {
        $this->repository->deleteSession($sessionId);
    }

    public function createSession(Session $session): Session
    {
        return $this->repository->createSession($session);
    }

    public function readSession(string $sessionId): ?Session
    {
        return $this->repository->readSession($sessionId);
    }

    public function createAgent(
        string $sessionId,
        SessionAgent $sessionAgent,
    ): void {
        $this->repository->createAgent($sessionId, $sessionAgent);
    }

    public function readAgent(string $sessionId, string $agentId): ?SessionAgent
    {
        return $this->repository->readAgent($sessionId, $agentId);
    }

    public function updateAgent(
        string $sessionId,
        SessionAgent $sessionAgent,
    ): void {
        $this->repository->updateAgent($sessionId, $sessionAgent);
    }

    public function createMessage(
        string $sessionId,
        string $agentId,
        SessionMessage $sessionMessage,
    ): void {
        $this->repository->createMessage($sessionId, $agentId, $sessionMessage);
    }

    public function readMessage(
        string $sessionId,
        string $agentId,
        int $messageId,
    ): ?SessionMessage {
        return $this->repository->readMessage($sessionId, $agentId, $messageId);
    }

    public function updateMessage(
        string $sessionId,
        string $agentId,
        SessionMessage $sessionMessage,
    ): void {
        $this->repository->updateMessage($sessionId, $agentId, $sessionMessage);
    }

    /** @return list<SessionMessage> */
    public function listMessages(
        string $sessionId,
        string $agentId,
        ?int $limit = null,
        int $offset = 0,
    ): array {
        return $this->repository->listMessages(
            $sessionId,
            $agentId,
            $limit,
            $offset,
        );
    }

    public function createMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void {
        $this->repository->createMultiAgent($sessionId, $multiAgent);
    }

    /** @return array<string, mixed>|null */
    public function readMultiAgent(
        string $sessionId,
        string $multiAgentId,
    ): ?array {
        return $this->repository->readMultiAgent($sessionId, $multiAgentId);
    }

    public function updateMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void {
        $this->repository->updateMultiAgent($sessionId, $multiAgent);
    }

    public function initializeMultiAgent(
        object $multiAgent,
        ?string $sessionId = null,
    ): void {
        $sessionId = $this->resolveManagedSessionId($sessionId);
        $multiAgentId = $this->multiAgentId($multiAgent);
        $state = $this->repository->readMultiAgent($sessionId, $multiAgentId);
        if ($state === null) {
            $this->repository->createMultiAgent($sessionId, $multiAgent);
            return;
        }

        if (method_exists($multiAgent, "deserializeState")) {
            $multiAgent->deserializeState($state);
        }
    }

    public function syncMultiAgent(
        object $multiAgent,
        ?string $sessionId = null,
    ): void {
        $sessionId = $this->resolveManagedSessionId($sessionId);
        $multiAgentId = $this->multiAgentId($multiAgent);
        if (
            $this->repository->readMultiAgent($sessionId, $multiAgentId) ===
            null
        ) {
            $this->repository->createMultiAgent($sessionId, $multiAgent);
            return;
        }

        $this->repository->updateMultiAgent($sessionId, $multiAgent);
    }

    public function saveSnapshotAt(
        SnapshotLocation $location,
        Snapshot $snapshot,
        ?string $snapshotId = null,
        bool $isLatest = false,
    ): string {
        $snapshotId ??= $isLatest ? "latest" : ($this->snapshotIdGenerator)();
        $this->repository->saveScopedSnapshot(
            $location,
            $snapshotId,
            $snapshot,
            $isLatest,
        );

        return $snapshotId;
    }

    public function loadSnapshotAt(
        SnapshotLocation $location,
        ?string $snapshotId = null,
    ): ?Snapshot {
        return $this->repository->loadScopedSnapshot($location, $snapshotId);
    }

    /** @return list<string> */
    public function listSnapshotIdsAt(
        SnapshotLocation $location,
        ?int $limit = null,
        ?string $startAfter = null,
    ): array {
        return $this->repository->listScopedSnapshotIds(
            $location,
            $limit,
            $startAfter,
        );
    }

    public function loadManifest(SnapshotLocation $location): SnapshotManifest
    {
        return $this->repository->loadManifest($location);
    }

    public function saveManifest(
        SnapshotLocation $location,
        SnapshotManifest $manifest,
    ): void {
        $this->repository->saveManifest($location, $manifest);
    }

    private function ensureManagedSession(): void
    {
        if ($this->sessionId === null) {
            return;
        }

        if ($this->repository->readSession($this->sessionId) === null) {
            $this->repository->createSession(
                new Session($this->sessionId, SessionType::Agent),
            );
        }
    }

    private function resolveManagedSessionId(?string $sessionId): string
    {
        $resolved = $sessionId ?? $this->sessionId;
        if ($resolved === null || $resolved === "") {
            throw new \RuntimeException(
                "A session id is required for fine-grained session operations.",
            );
        }

        return $resolved;
    }

    private function multiAgentId(object $multiAgent): string
    {
        if (method_exists($multiAgent, "id")) {
            $id = $multiAgent->id();
            if (is_string($id) && $id !== "") {
                return $id;
            }
        }

        if (isset($multiAgent->id) && is_string($multiAgent->id)) {
            return $multiAgent->id;
        }

        throw new \InvalidArgumentException(
            "Multi-agent object must expose a non-empty id.",
        );
    }

    private static function generateSnapshotId(): string
    {
        return gmdate("YmdHis") . "-" . bin2hex(random_bytes(4));
    }
}
