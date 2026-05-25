<?php

declare(strict_types=1);

namespace Strands\Experimental\Checkpoint;

use Strands\Agent\Snapshot;

final class CheckpointManager
{
    public function __construct(private readonly CheckpointStore $store = new InMemoryCheckpointStore())
    {
    }

    /**
     * @param Snapshot|array<string, mixed> $snapshot
     * @param array<string, mixed> $appData
     */
    public function create(
        CheckpointPosition|string $position,
        int $cycleIndex,
        Snapshot|array $snapshot = [],
        array $appData = [],
    ): Checkpoint {
        return new Checkpoint(
            position: is_string($position) ? CheckpointPosition::from($position) : $position,
            cycleIndex: $cycleIndex,
            snapshot: $snapshot instanceof Snapshot ? $snapshot->toArray() : $snapshot,
            appData: $appData,
        );
    }

    public function save(Checkpoint $checkpoint, ?string $checkpointId = null): string
    {
        $id = $checkpointId ?? sprintf('%s-%d', $checkpoint->position->value, $checkpoint->cycleIndex);
        $this->store->save($id, $checkpoint);

        return $id;
    }

    public function load(string $checkpointId): Checkpoint
    {
        $checkpoint = $this->store->load($checkpointId);
        if (!$checkpoint instanceof Checkpoint) {
            throw new \RuntimeException(sprintf('Checkpoint not found: %s', $checkpointId));
        }

        return $checkpoint;
    }

    public function latest(): ?Checkpoint
    {
        $ids = $this->store->list();
        $lastId = $ids === [] ? null : $ids[array_key_last($ids)];
        if ($lastId === null) {
            return null;
        }

        return $this->store->load($lastId);
    }

    /** @return list<string> */
    public function list(): array
    {
        return $this->store->list();
    }

    public function delete(string $checkpointId): void
    {
        $this->store->delete($checkpointId);
    }
}
