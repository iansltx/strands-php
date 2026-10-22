<?php

declare(strict_types=1);

namespace Strands\Storage\Search;

use Strands\Storage\Storage;
use Strands\Storage\StorageSearchResult;

/** A public requiresHostFs=true flag opts a strategy out of sandboxed storage. */
interface SearchStrategy
{
    /**
     * Keys are relative to the supplied storage scope. Persistent indexes must
     * identify the actual backend directory/prefix, not just the key or object.
     */
    public function index(Storage $storage, string $key, string $data): void;

    /** @return list<StorageSearchResult> */
    public function search(Storage $storage, string $query): array;
}
