<?php

declare(strict_types=1);

namespace Strands\Storage;

use Strands\Storage\Search\KeywordSearchStrategy;
use Strands\Storage\Search\SearchStrategy;

final class InMemoryStorage extends AbstractStorage implements ScopedStorage
{
    /** @var \ArrayObject<int|string, string> */
    private \ArrayObject $data;
    private string $prefix = '';

    public function __construct(SearchStrategy $searchStrategy = new KeywordSearchStrategy())
    {
        parent::__construct($searchStrategy);
        $this->data = new \ArrayObject();
    }

    public function write(string $key, string $data): void
    {
        $key = StorageKey::normalize($key);
        $this->data[$this->prefix . $key] = $data;
        $this->searchStrategy->index($this, $key, $data);
    }

    public function read(string $key): ?string
    {
        return $this->data[$this->prefix . StorageKey::normalize($key)] ?? null;
    }

    public function delete(string $key): void
    {
        unset($this->data[$this->prefix . StorageKey::normalize($key)]);
    }

    /** @return list<string> */
    public function list(string $query = ''): array
    {
        $prefix = $this->prefix . StorageKey::prefix($query);
        $keys = [];
        foreach ($this->data as $key => $data) {
            $key = (string) $key;
            if (str_starts_with($key, $prefix)) {
                $keys[] = substr($key, strlen($this->prefix));
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    public function scopedBackend(string $prefix): self
    {
        $prefix = rtrim(StorageKey::prefix($prefix), '/');
        $scoped = clone $this;
        $scoped->prefix = $this->prefix . ($prefix === '' ? '' : $prefix . '/');

        return $scoped;
    }

    public function isEphemeral(): bool
    {
        return true;
    }
}
