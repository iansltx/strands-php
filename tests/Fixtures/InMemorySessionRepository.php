<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Agent\Snapshot;
use Strands\Session\SessionRepository;

final class InMemorySessionRepository implements SessionRepository
{
    /** @var array<string, array<string, Snapshot>> */
    private array $snapshots = [];

    /** @var array<string, \Strands\Session\Session> */
    private array $sessions = [];

    /** @var array<string, array<string, \Strands\Session\SessionAgent>> */
    private array $agents = [];

    /** @var array<string, array<string, array<int, \Strands\Session\SessionMessage>>> */
    private array $messages = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $multiAgents = [];

    /** @var array<string, array<string, Snapshot>> */
    private array $scopedSnapshots = [];

    /** @var array<string, \Strands\Session\SnapshotManifest> */
    private array $manifests = [];

    public function createSession(
        \Strands\Session\Session $session,
    ): \Strands\Session\Session {
        $this->sessions[$session->sessionId] = $session;

        return $session;
    }

    public function readSession(string $sessionId): ?\Strands\Session\Session
    {
        return $this->sessions[$sessionId] ?? null;
    }

    public function createAgent(
        string $sessionId,
        \Strands\Session\SessionAgent $sessionAgent,
    ): void {
        $this->agents[$sessionId][$sessionAgent->agentId] = $sessionAgent;
    }

    public function readAgent(
        string $sessionId,
        string $agentId,
    ): ?\Strands\Session\SessionAgent {
        return $this->agents[$sessionId][$agentId] ?? null;
    }

    public function updateAgent(
        string $sessionId,
        \Strands\Session\SessionAgent $sessionAgent,
    ): void {
        $this->agents[$sessionId][$sessionAgent->agentId] = $sessionAgent;
    }

    public function createMessage(
        string $sessionId,
        string $agentId,
        \Strands\Session\SessionMessage $sessionMessage,
    ): void {
        $this->messages[$sessionId][$agentId][
            $sessionMessage->messageId
        ] = $sessionMessage;
    }

    public function readMessage(
        string $sessionId,
        string $agentId,
        int $messageId,
    ): ?\Strands\Session\SessionMessage {
        return $this->messages[$sessionId][$agentId][$messageId] ?? null;
    }

    public function updateMessage(
        string $sessionId,
        string $agentId,
        \Strands\Session\SessionMessage $sessionMessage,
    ): void {
        $this->messages[$sessionId][$agentId][
            $sessionMessage->messageId
        ] = $sessionMessage;
    }

    /** @return list<\Strands\Session\SessionMessage> */
    public function listMessages(
        string $sessionId,
        string $agentId,
        ?int $limit = null,
        int $offset = 0,
    ): array {
        $messages = array_values($this->messages[$sessionId][$agentId] ?? []);
        usort(
            $messages,
            static fn(
                \Strands\Session\SessionMessage $left,
                \Strands\Session\SessionMessage $right,
            ): int => $left->messageId <=> $right->messageId,
        );

        return array_slice($messages, $offset, $limit);
    }

    public function createMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void {
        $this->multiAgents[$sessionId][
            $this->multiAgentId($multiAgent)
        ] = $this->serializeMultiAgent($multiAgent);
    }

    /** @return array<string, mixed>|null */
    public function readMultiAgent(
        string $sessionId,
        string $multiAgentId,
    ): ?array {
        return $this->multiAgents[$sessionId][$multiAgentId] ?? null;
    }

    public function updateMultiAgent(
        string $sessionId,
        object $multiAgent,
    ): void {
        $this->multiAgents[$sessionId][
            $this->multiAgentId($multiAgent)
        ] = $this->serializeMultiAgent($multiAgent);
    }

    public function saveSnapshot(
        string $sessionId,
        string $snapshotId,
        Snapshot $snapshot,
    ): void {
        $this->snapshots[$sessionId][$snapshotId] = $snapshot;
    }

    public function loadSnapshot(
        string $sessionId,
        string $snapshotId,
    ): ?Snapshot {
        return $this->snapshots[$sessionId][$snapshotId] ?? null;
    }

    /** @return list<string> */
    public function listSnapshotIds(string $sessionId): array
    {
        $snapshotIds = array_keys($this->snapshots[$sessionId] ?? []);
        rsort($snapshotIds, SORT_STRING);

        return $snapshotIds;
    }

    public function saveScopedSnapshot(
        \Strands\Session\SnapshotLocation $location,
        string $snapshotId,
        Snapshot $snapshot,
        bool $isLatest = false,
    ): void {
        $key = $this->locationKey($location);
        $this->scopedSnapshots[$key][$snapshotId] = $snapshot;
        if ($isLatest) {
            $this->scopedSnapshots[$key]["latest"] = $snapshot;
        }
    }

    public function loadScopedSnapshot(
        \Strands\Session\SnapshotLocation $location,
        ?string $snapshotId = null,
    ): ?Snapshot {
        return $this->scopedSnapshots[$this->locationKey($location)][
            $snapshotId ?? "latest"
        ] ?? null;
    }

    /** @return list<string> */
    public function listScopedSnapshotIds(
        \Strands\Session\SnapshotLocation $location,
        ?int $limit = null,
        ?string $startAfter = null,
    ): array {
        $ids = array_keys(
            $this->scopedSnapshots[$this->locationKey($location)] ?? [],
        );
        $ids = array_values(
            array_filter($ids, static fn(string $id): bool => $id !== "latest"),
        );
        sort($ids, SORT_STRING);
        if ($startAfter !== null) {
            $ids = array_values(
                array_filter(
                    $ids,
                    static fn(string $id): bool => $id > $startAfter,
                ),
            );
        }

        return $limit === null ? $ids : array_slice($ids, 0, $limit);
    }

    public function loadManifest(
        \Strands\Session\SnapshotLocation $location,
    ): \Strands\Session\SnapshotManifest {
        return $this->manifests[$this->locationKey($location)] ??
            \Strands\Session\SnapshotManifest::default();
    }

    public function saveManifest(
        \Strands\Session\SnapshotLocation $location,
        \Strands\Session\SnapshotManifest $manifest,
    ): void {
        $this->manifests[$this->locationKey($location)] = $manifest;
    }

    public function deleteSession(string $sessionId): void
    {
        unset(
            $this->snapshots[$sessionId],
            $this->sessions[$sessionId],
            $this->agents[$sessionId],
            $this->messages[$sessionId],
            $this->multiAgents[$sessionId],
        );

        foreach (array_keys($this->scopedSnapshots) as $key) {
            if (str_starts_with($key, $sessionId . "::")) {
                unset($this->scopedSnapshots[$key]);
            }
        }

        foreach (array_keys($this->manifests) as $key) {
            if (str_starts_with($key, $sessionId . "::")) {
                unset($this->manifests[$key]);
            }
        }
    }

    private function locationKey(
        \Strands\Session\SnapshotLocation $location,
    ): string {
        return $location->sessionId .
            "::" .
            $location->scope->value .
            "::" .
            $location->scopeId;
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

        throw new \InvalidArgumentException("Multi-agent id is required.");
    }

    /** @return array<string, mixed> */
    private function serializeMultiAgent(object $multiAgent): array
    {
        if (method_exists($multiAgent, "serializeState")) {
            $state = $multiAgent->serializeState();
            if (is_array($state)) {
                /** @var array<string, mixed> $state */
                return $state;
            }
        }

        if (isset($multiAgent->state) && is_array($multiAgent->state)) {
            /** @var array<string, mixed> $state */
            $state = $multiAgent->state;
            return $state;
        }

        return [];
    }
}
