<?php

declare(strict_types=1);

namespace Strands\Memory;

final readonly class SearchOptions
{
    public function __construct(public ?int $maxSearchResults = null)
    {
        if ($maxSearchResults !== null && $maxSearchResults < 1) {
            throw new \InvalidArgumentException('Memory search limit must be positive.');
        }
    }
}
