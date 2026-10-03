<?php

declare(strict_types=1);

namespace Strands\Storage;

use Strands\Storage\Search\KeywordSearchStrategy;
use Strands\Storage\Search\SearchStrategy;

abstract class AbstractStorage implements Storage
{
    public function __construct(protected readonly SearchStrategy $searchStrategy = new KeywordSearchStrategy())
    {
    }

    /** @return list<StorageSearchResult> */
    public function search(string $query): array
    {
        return $this->searchStrategy->search($this, $query);
    }

    public function namespace(string $prefix): Storage
    {
        return new NamespacedStorage($this, $prefix);
    }

    public function isEphemeral(): bool
    {
        return false;
    }
}
