<?php

declare(strict_types=1);

namespace Strands\Storage;

use Strands\Sandbox\Sandbox;

/** The built-in marker for a caller-owned storage namespace. */
final class NamespacedStorage extends AbstractStorage
{
    private readonly Storage $storage;
    private readonly string $prefix;

    public function __construct(Storage $storage, string $prefix)
    {
        parent::__construct();
        $prefix = rtrim(StorageKey::prefix($prefix), '/');
        while ($storage instanceof self) {
            $prefix = $storage->prefix . $prefix;
            $storage = $storage->storage;
        }
        if ($storage instanceof ScopedStorage) {
            // Native scoped backends retain their strategy and index relative keys;
            // forwarding writes/searches to the root would pollute their corpus.
            $this->storage = $storage->scopedBackend($prefix);
            $this->prefix = '';
        } else {
            $this->storage = $storage;
            $this->prefix = $prefix === '' ? '' : rtrim($prefix, '/') . '/';
        }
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
        if ($this->prefix === '') {
            return $this->storage->search($query);
        }

        // Third-party backends without native scoping keep the generic prefixed view.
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
        return new self($this, $prefix);
    }

    /** Host directory for filesystem strategies, or null for remote/in-memory storage. */
    public function localDirectory(): ?string
    {
        return $this->storage instanceof LocalFileStorage ? $this->storage->localDirectory() : null;
    }

    public function forSandbox(Sandbox $sandbox): self
    {
        if (!$this->storage instanceof LocalFileStorage) {
            return $this;
        }
        $bound = $this->storage->forSandbox($sandbox);

        return $bound === $this->storage ? $this : new self($bound, '');
    }

    public function isEphemeral(): bool
    {
        return $this->storage->isEphemeral();
    }
}
