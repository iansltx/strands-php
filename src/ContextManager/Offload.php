<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\ContextManager\Strategies\DeferredToolLoadingStrategy;
use Strands\ContextManager\Strategies\DropStrategy;
use Strands\ContextManager\Strategies\SummarizeStrategy;
use Strands\ContextManager\Strategies\TruncateStrategy;

/**
 * Factory for creating offload strategies via Offload::truncate(), Offload::drop(), etc.
 *
 * Example:
 *   Offload::truncate(OffloadTarget::ToolResults, new TruncateConfig(previewTokens: 750))->when(blockThreshold: 1500);
 *   Offload::summarize(OffloadTarget::Any)->when(contextUtilization: '85%', preserveRecent: 2);
 *   Offload::drop(OffloadTarget::ToolResultErrors)->when(blockThreshold: 500);
 */
final class Offload
{
    private function __construct()
    {
    }

    /** @param OffloadTarget|OffloadToolFilter|list<string> $target */
    public static function drop(OffloadTarget|OffloadToolFilter|array $target): DropStrategy
    {
        return new DropStrategy(is_array($target) ? OffloadToolFilter::parse($target) : $target);
    }

    /** @param OffloadTarget|OffloadToolFilter|list<string> $target */
    public static function truncate(
        OffloadTarget|OffloadToolFilter|array $target,
        ?TruncateConfig $config = null,
    ): TruncateStrategy {
        return new TruncateStrategy(is_array($target) ? OffloadToolFilter::parse($target) : $target, $config);
    }

    /** @param OffloadTarget|OffloadToolFilter|list<string> $target */
    public static function summarize(
        OffloadTarget|OffloadToolFilter|array $target,
        ?SummarizeConfig $config = null,
    ): SummarizeStrategy {
        return new SummarizeStrategy(is_array($target) ? OffloadToolFilter::parse($target) : $target, $config);
    }

    /** @param 'toolSpecs'|list<string> $target */
    public static function defer(string|array $target = 'toolSpecs'): DeferredToolLoadingStrategy
    {
        return new DeferredToolLoadingStrategy($target);
    }
}
