<?php

declare(strict_types=1);

namespace Strands\Memory;

final readonly class MemoryToolConfig
{
    /** @param list<string>|null $stores */
    public function __construct(public ?string $name = null, public ?string $description = null, public ?array $stores = null)
    {
    }
}
