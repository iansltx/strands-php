<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Memory\MemoryStore;
use Strands\Memory\AddMessagesMemoryStore;
use Strands\Memory\WritableMemoryStore;

/**
 * Resolves a store's extraction setting into a concrete config.
 *
 * The single place the bool|config shorthand is interpreted and per-store
 * defaults are applied, so the MemoryManager and ExtractionCoordinator never
 * re-apply defaults or normalize shapes themselves.
 */
final class ExtractionResolver
{
    /**
     * Default cadence when an ExtractionConfig omits its trigger: extract every
     * N turns.
     */
    public const int DEFAULT_TRIGGER_TURNS = 5;

    /**
     * Resolve a store's extraction setting into a ResolvedExtractionConfig.
     *
     * The single place the boolean shorthand is interpreted: false/null is off
     * (returns null), true enables all defaults, an ExtractionConfig defaults
     * its unset fields. The defaults are:
     *
     * - triggers: every DEFAULT_TRIGGER_TURNS turns. An explicit empty list is
     *   left empty for the MemoryManager to reject.
     * - extractor: chosen from the methods the store implements. A store that
     *   implements only add cannot extract server-side, so it defaults to a
     *   ModelExtractor that distills facts client-side (via model calls) and
     *   stores each one through add. A store that implements addMessages
     *   supports server-side extraction, so it defaults to no extractor: the
     *   manager hands raw messages to addMessages and the backend extracts them
     *   itself, with no model call.
     * - filter: MemoryMessageFilter::default().
     */
    public static function resolve(ExtractionConfig|bool|null $extraction, MemoryStore $store): ?ResolvedExtractionConfig
    {
        if ($extraction === null || $extraction === false) {
            return null;
        }
        $config = $extraction === true ? new ExtractionConfig() : $extraction;

        $triggers = $config->trigger ?? [new IntervalTrigger(self::DEFAULT_TRIGGER_TURNS)];

        $extractor = $config->extractor;
        if (
            $extractor === null
            && $store instanceof WritableMemoryStore
            && !$store instanceof AddMessagesMemoryStore
        ) {
            $extractor = new ModelExtractor();
        }

        return new ResolvedExtractionConfig(
            $triggers,
            $extractor,
            $config->filter ?? MemoryMessageFilter::default(),
        );
    }
}
