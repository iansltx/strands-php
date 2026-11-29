<?php

declare(strict_types=1);

namespace Strands\Harness\Internal;

use Strands\Memory\MemoryEntry;
use Strands\Memory\MemoryStore;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\MemoryStoreLifecycle;
use Strands\Memory\SearchOptions;

/** @internal A child may search a shared store without acquiring its write capabilities. */
final readonly class RecallOnlyMemoryStore implements MemoryStore, MemoryStoreLifecycle
{
    private MemoryStoreConfig $config;

    public function __construct(private MemoryStore $store)
    {
        $original = $store->config();
        $this->config = new MemoryStoreConfig($original->name, $original->description, $original->maxSearchResults);
    }

    public function config(): MemoryStoreConfig
    {
        return $this->config;
    }

    /** @return list<MemoryEntry> */
    public function search(string $query, ?SearchOptions $options = null): array
    {
        return $this->store->search($query, $options);
    }

    public function initialize(): void
    {
        if ($this->store instanceof MemoryStoreLifecycle) {
            $this->store->initialize();
        }
    }
}
