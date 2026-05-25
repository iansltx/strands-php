<?php

declare(strict_types=1);

namespace Strands\Session;

use Strands\Agent\Snapshot;

interface SessionRepository
{
    public function createSession(Session $session): Session;

    public function readSession(string $sessionId): ?Session;

    public function createAgent(
        string $sessionId,
        SessionAgent $sessionAgent,
    ): void;

    public function readAgent(
        string $sessionId,
        string $agentId,
    ): ?SessionAgent;

    public function updateAgent(
        string $sessionId,
        SessionAgent $sessionAgent,
    ): void;

    public function createMessage(
        string $sessionId,
        string $agentId,
        SessionMessage $sessionMessage,
    ): void;

    public function readMessage(
        string $sessionId,
        string $agentId,
        int $messageId,
    ): ?SessionMessage;

    public function updateMessage(
        string $sessionId,
        string $agentId,
        SessionMessage $sessionMessage,
    ): void;

    /** @return list<SessionMessage> */
    public function listMessages(
        string $sessionId,
        string $agentId,
        ?int $limit = null,
        int $offset = 0,
    ): array;

    public function createMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void;

    /** @return array<string, mixed>|null */
    public function readMultiAgent(
        string $sessionId,
        string $multiAgentId,
    ): ?array;

    public function updateMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void;

    public function saveSnapshot(
        string $sessionId,
        string $snapshotId,
        Snapshot $snapshot,
    ): void;

    public function loadSnapshot(
        string $sessionId,
        string $snapshotId,
    ): ?Snapshot;

    /**
     * Return snapshot IDs ordered from newest to oldest.
     *
     * @return list<string>
     */
    public function listSnapshotIds(string $sessionId): array;

    public function saveScopedSnapshot(
        SnapshotLocation $location,
        string $snapshotId,
        Snapshot $snapshot,
        bool $isLatest = false,
    ): void;

    public function loadScopedSnapshot(
        SnapshotLocation $location,
        ?string $snapshotId = null,
    ): ?Snapshot;

    /** @return list<string> */
    public function listScopedSnapshotIds(
        SnapshotLocation $location,
        ?int $limit = null,
        ?string $startAfter = null,
    ): array;

    public function loadManifest(SnapshotLocation $location): SnapshotManifest;

    public function saveManifest(
        SnapshotLocation $location,
        SnapshotManifest $manifest,
    ): void;

    public function deleteSession(string $sessionId): void;
}
