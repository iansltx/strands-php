<?php

declare(strict_types=1);

namespace Strands\Memory;

use Strands\Memory\Extraction\ExtractionConfig;

final readonly class MemoryStoreConfig
{
    public function __construct(
        public string $name,
        public ?string $description = null,
        public ?int $maxSearchResults = null,
        public bool $writable = false,
        public ExtractionConfig|bool|null $extraction = null,
    ) {
        if ($name === '' || ($maxSearchResults !== null && $maxSearchResults < 1)) {
            throw new \InvalidArgumentException('Memory store requires a name and a positive search limit.');
        }
    }
}
