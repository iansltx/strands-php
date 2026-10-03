<?php

declare(strict_types=1);

namespace Strands\Storage;

final class NamespacedStorage extends AbstractStorage
{
    private readonly string $prefix;

    public function __construct(private readonly Storage $storage, string $prefix)
    {
        parent::__construct();
        $prefix = rtrim(StorageKey::prefix($prefix), '/');
        $this->prefix = $prefix === '' ? '' : $prefix . '/';
    }

    public function write(string $key, string $data): void
    {
        $this->storage->write($this->prefix . StorageKey::normalize($key), $data);
    }

    public function read(string $key): ?string
    {
        return $this->storage->read($this->prefix . StorageKey::normalize($key));
    }

    public function delete(string $key): void
    {
        $this->storage->delete($this->prefix . StorageKey::normalize($key));
    }

    /** @return list<string> */
    public function list(string $query = ''): array
    {
        return array_values(array_map(
            fn(string $key): string => substr($key, strlen($this->prefix)),
            array_filter(
                $this->storage->list($this->prefix . StorageKey::prefix($query)),
                fn(string $key): bool => str_starts_with($key, $this->prefix),
            ),
        ));
    }

    /** @return list<StorageSearchResult> */
    public function search(string $query): array
    {
        $results = [];
        foreach ($this->storage->search($query) as $result) {
            if (str_starts_with($result->key, $this->prefix)) {
                $results[] = new StorageSearchResult(
                    substr($result->key, strlen($this->prefix)),
                    $result->score,
                    $result->data,
                );
            }
        }

        return $results;
    }

    public function namespace(string $prefix): Storage
    {
        return new self($this->storage, $this->prefix . StorageKey::prefix($prefix));
    }

    public function isEphemeral(): bool
    {
        return $this->storage->isEphemeral();
    }
}
