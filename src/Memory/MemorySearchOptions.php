<?php

declare(strict_types=1);

namespace Strands\Memory;

final readonly class MemorySearchOptions
{
    /** @param list<string>|null $stores */
    public function __construct(public ?int $maxSearchResults = null, public ?array $stores = null)
    {
        if ($maxSearchResults !== null && $maxSearchResults < 1) {
            throw new \InvalidArgumentException('Memory search limit must be positive.');
        }
    }
}
