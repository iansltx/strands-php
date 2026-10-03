<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

/**
 * Per-store automatic-extraction configuration.
 *
 * trigger: when to run extraction, as zero or more triggers; multiple triggers
 * compose (extraction runs whenever any fires). Omit to default to every 5
 * turns; an explicit empty list is rejected when the manager is constructed.
 * extractor: how to turn messages into entries. When set, the store must
 * implement add. When omitted, the default depends on the store's write
 * methods: a store implementing only add defaults to a ModelExtractor that
 * distills facts client-side, while a store implementing addMessages uses
 * server-side extraction (the manager hands the filtered messages straight to
 * addMessages, no model call).
 * filter: content blocks to strip before extraction. Defaults to
 * MemoryMessageFilter::default() (excludes toolUse / toolResult). Pass
 * a MemoryMessageFilter with an empty exclude list to keep tool blocks.
 */
final readonly class ExtractionConfig
{
    /** @var list<ExtractionTrigger>|null */
    public array|null $trigger;

    /**
     * @param ExtractionTrigger|list<ExtractionTrigger>|null $trigger
     */
    public function __construct(
        ExtractionTrigger|array|null $trigger = null,
        public ?Extractor $extractor = null,
        public ?MemoryMessageFilter $filter = null,
    ) {
        if (is_array($trigger) && !array_is_list($trigger)) {
            throw new \InvalidArgumentException('Extraction triggers must be passed as a list.');
        }
        $this->trigger = $trigger instanceof ExtractionTrigger ? [$trigger] : $trigger;
    }
}
