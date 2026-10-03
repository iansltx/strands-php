<?php

declare(strict_types=1);

namespace Strands\Experimental\Checkpoint;

final class CheckpointManager
{
    public function __construct(private readonly CheckpointStore $store = new InMemoryCheckpointStore())
    {
    }

    public function create(CheckpointPosition|string $position, int $cycleIndex): Checkpoint
    {
        return new Checkpoint(
            position: is_string($position) ? CheckpointPosition::from($position) : $position,
            cycleIndex: $cycleIndex,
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
