<?php

declare(strict_types=1);

namespace Strands\Storage;

final readonly class StorageSearchResult
{
    public function __construct(public string $key, public float $score, public ?string $data = null)
    {
    }
}
