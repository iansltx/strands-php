<?php

declare(strict_types=1);

namespace Strands\Memory;

interface WritableMemoryStore extends MemoryStore
{
    /** @param array<string, mixed>|null $metadata */
    public function add(string $content, ?array $metadata = null): mixed;
}
