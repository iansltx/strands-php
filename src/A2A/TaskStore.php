<?php

declare(strict_types=1);

namespace Strands\A2A;

interface TaskStore
{
    /** @param array<string, mixed> $task */
    public function save(array $task): void;

    /** @return array<string, mixed>|null */
    public function find(string $taskId): ?array;
}
