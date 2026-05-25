<?php

declare(strict_types=1);

namespace Strands\Experimental\Checkpoint;

final class InMemoryCheckpointStore implements CheckpointStore
{
    /** @var array<string, Checkpoint> */
    private array $checkpoints = [];

    public function save(string $checkpointId, Checkpoint $checkpoint): void
    {
        if ($checkpointId === "") {
            throw new \InvalidArgumentException(
                "Checkpoint id cannot be empty.",
            );
        }

        $this->checkpoints[$checkpointId] = $checkpoint;
    }

    public function load(string $checkpointId): ?Checkpoint
    {
        return $this->checkpoints[$checkpointId] ?? null;
    }

    public function delete(string $checkpointId): void
    {
        unset($this->checkpoints[$checkpointId]);
    }

    /** @return list<string> */
    public function list(): array
    {
        return array_keys($this->checkpoints);
    }
}
