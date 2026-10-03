<?php

declare(strict_types=1);

namespace Strands\Memory;

final readonly class MemoryAddOptions
{
    /**
     * @param list<string>|null $stores
     * @param array<string, mixed>|null $metadata
     */
    public function __construct(public ?array $stores = null, public ?array $metadata = null)
    {
    }
}
