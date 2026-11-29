<?php

declare(strict_types=1);

namespace Strands\Storage\Search;

use Strands\Storage\Storage;

interface RemovableSearchStrategy extends SearchStrategy
{
    public function remove(Storage $storage, string $key): void;
}
