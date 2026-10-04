<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\Snapshot;
use Strands\Types\SnapshotException;

/**
 * Snapshot capture and restore for multi-agent orchestrators (Graph and Swarm).
 *
 * Mirrors upstream `strands/multiagent/_snapshot.py`: wraps an orchestrator's serialized
 * execution state in the versioned {@see Snapshot} envelope (scope `multiAgent`) so the
 * persisted format can evolve.
 *
 * Well-known keys in the snapshot data:
 *
 * - `orchestratorId` — orchestrator identity, verified on load.
 * - `state` — the orchestrator's serialized execution state.
 */
final class MultiAgentSnapshot
{
    /**
     * Capture an orchestrator's execution state as a versioned snapshot.
     *
     * @param array<string, mixed>|null $appData Application-owned data. Strands does not
     *     read or modify it.
     */
    public static function takeSnapshot(
        Graph|Swarm $orchestrator,
        ?array $appData = null,
    ): Snapshot {
        return Snapshot::multiAgent(
            $orchestrator->id(),
            $orchestrator->serializeState(),
            $appData ?? [],
        );
    }

    /**
     * Restore an orchestrator's execution state from a snapshot.
     *
     * @throws SnapshotException If the snapshot is not a current-schema `multiAgent`
     *     snapshot, or its orchestrator id does not match the target orchestrator's id.
     */
    public static function loadSnapshot(
        Graph|Swarm $orchestrator,
        Snapshot $snapshot,
    ): void {
        $snapshot->validate();
        if ($snapshot->scope !== Snapshot::SCOPE_MULTI_AGENT) {
            throw new SnapshotException(
                sprintf(
                    "Expected snapshot scope 'multiAgent', got '%s'.",
                    $snapshot->scope,
                ),
            );
        }

        $data = $snapshot->data();
        $snapshotOrchestratorId =
            $data["orchestratorId"] ?? ($data["orchestrator_id"] ?? null);
        if (!is_string($snapshotOrchestratorId)) {
            throw new SnapshotException(
                "Multi-agent snapshot data must carry an orchestrator id.",
            );
        }

        if ($snapshotOrchestratorId !== $orchestrator->id()) {
            throw new SnapshotException(
                sprintf(
                    "Snapshot orchestrator id mismatch: expected '%s', got '%s'.",
                    $orchestrator->id(),
                    $snapshotOrchestratorId,
                ),
            );
        }

        $state = $data["state"] ?? null;
        if (!is_array($state)) {
            throw new SnapshotException(
                "Multi-agent snapshot data must carry an orchestrator state.",
            );
        }

        $orchestrator->deserializeState($state);
    }
}
