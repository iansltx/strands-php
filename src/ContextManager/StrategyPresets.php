<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\ContextManager\Strategies\DropStrategy;
use Strands\ContextManager\Strategies\SummarizeStrategy;
use Strands\ContextManager\Strategies\TruncateStrategy;

/**
 * Named building blocks that resolve to concrete strategy configurations.
 *
 * Preset definitions (thresholds, methods, conditions) are internal defaults
 * and may change between releases as we tune based on real-world usage data.
 * Treat the preset name as the stable contract, not its expansion. Use raw
 * Offload strategies when you need a specific, pinned configuration.
 */
final class StrategyPresets
{
    public const PRESET_NAMES = [
        'proactive_summarization',
        'large_tool_offloading',
        'overflow_protection',
        'stale_tool_cleanup',
        'deferred_tool_loading',
    ];

    private function __construct()
    {
    }

    /**
     * Resolve a preset name to its default strategy array.
     *
     * @return list<ContextStrategy>
     */
    public static function resolvePreset(string $name): array
    {
        return match ($name) {
            'proactive_summarization' => [
                Offload::summarize(OffloadTarget::Any)->when(utilization: 0.7, preserveRecent: 0.7),
            ],
            'large_tool_offloading' => [
                Offload::truncate(OffloadTarget::ToolResults, new TruncateConfig(previewTokens: 1000))
                    ->when(threshold: 2500),
            ],
            'overflow_protection' => [
                Offload::truncate(OffloadTarget::Any)->when(utilization: 1.0, preserveRecent: 4),
            ],
            'stale_tool_cleanup' => [
                Offload::drop(OffloadTarget::ToolResults)->when(preserveRecent: 5),
            ],
            'deferred_tool_loading', 'deferredToolLoading' => [
                Offload::defer()->when(toolCount: 20),
            ],
            default => throw new \InvalidArgumentException(sprintf(
                'Unknown strategy preset: "%s". Valid presets: %s',
                $name,
                implode(', ', self::PRESET_NAMES),
            )),
        };
    }

    /**
     * Resolve a mixed list of strategies and preset names into a flat strategy list.
     *
     * @param list<ContextStrategy|string> $entries
     * @return list<ContextStrategy>
     */
    public static function resolveStrategies(array $entries): array
    {
        $strategies = [];
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                foreach (self::resolvePreset($entry) as $strategy) {
                    $strategies[] = $strategy;
                }
                continue;
            }
            $strategies[] = $entry;
        }

        return $strategies;
    }
}
