<?php

declare(strict_types=1);

namespace Strands\Storage\Search;

final readonly class Bm25SearchStrategyConfig
{
    /** An explicit database path can hold only one storage directory's index at a time. */
    public function __construct(public ?string $dbPath = null)
    {
    }
}
