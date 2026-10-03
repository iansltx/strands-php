<?php

declare(strict_types=1);

namespace Strands\Storage;

final class InMemoryStorage extends AbstractStorage
{
    /** @var array<string, string> */
    private array $data = [];

    public function write(string $key, string $data): void
    {
        $key = StorageKey::normalize($key);
        $this->data[$key] = $data;
        $this->searchStrategy->index($this, $key, $data);
    }

    public function read(string $key): ?string
    {
        return $this->data[StorageKey::normalize($key)] ?? null;
    }

    public function delete(string $key): void
    {
        unset($this->data[StorageKey::normalize($key)]);
    }

    /** @return list<string> */
    public function list(string $query = ''): array
    {
        $prefix = StorageKey::prefix($query);
        $keys = array_values(array_filter(
            array_keys($this->data),
            static fn(string $key): bool => str_starts_with($key, $prefix),
        ));
        sort($keys, SORT_STRING);

        return $keys;
    }

    public function isEphemeral(): bool
    {
        return true;
    }
}
