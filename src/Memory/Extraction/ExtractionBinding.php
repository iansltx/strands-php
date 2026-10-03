<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Memory\MemoryStore;

/**
 * A store paired with its fully-resolved extraction config.
 */
final readonly class ExtractionBinding
{
    public function __construct(
        public readonly MemoryStore $store,
        public readonly ResolvedExtractionConfig $config,
    ) {
    }
}
