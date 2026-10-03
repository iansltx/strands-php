<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

/**
 * An ExtractionConfig with every field resolved to a concrete value.
 *
 * Produced by ExtractionResolver so the MemoryManager and
 * ExtractionCoordinator never have to re-apply defaults or normalize shapes.
 */
final readonly class ResolvedExtractionConfig
{
    /**
     * @param list<ExtractionTrigger> $triggers
     */
    public function __construct(
        public array $triggers,
        public ?Extractor $extractor,
        public MemoryMessageFilter $filter,
    ) {
    }
}
