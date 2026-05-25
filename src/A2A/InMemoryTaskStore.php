<?php

declare(strict_types=1);

namespace Strands\A2A;

final class InMemoryTaskStore implements TaskStore
{
    /** @var array<string, array<string, mixed>> */
    private array $tasks = [];

    /** @param array<string, mixed> $task */
    public function save(array $task): void
    {
        $id = $task["id"] ?? null;
        if (!is_string($id) || $id === "") {
            throw new \InvalidArgumentException(
                "A2A task store records must include a non-empty id.",
            );
        }

        $this->tasks[$id] = $task;
    }

    /** @return array<string, mixed>|null */
    public function find(string $taskId): ?array
    {
        return $this->tasks[$taskId] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return $this->tasks;
    }
}
