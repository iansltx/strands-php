<?php

declare(strict_types=1);

namespace Strands\Experimental\Checkpoint;

interface CheckpointStore
{
    public function save(string $checkpointId, Checkpoint $checkpoint): void;

    public function load(string $checkpointId): ?Checkpoint;

    public function delete(string $checkpointId): void;

    /** @return list<string> */
    public function list(): array;
}
