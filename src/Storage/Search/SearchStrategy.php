<?php

declare(strict_types=1);

namespace Strands\Storage\Search;

use Strands\Storage\Storage;
use Strands\Storage\StorageSearchResult;

interface SearchStrategy
{
    public function index(Storage $storage, string $key, string $data): void;

    /** @return list<StorageSearchResult> */
    public function search(Storage $storage, string $query): array;
}
