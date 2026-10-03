<?php

declare(strict_types=1);

namespace Strands\Memory;

interface MemoryStore
{
    public function config(): MemoryStoreConfig;

    /** @return list<MemoryEntry> */
    public function search(string $query, ?SearchOptions $options = null): array;
}
