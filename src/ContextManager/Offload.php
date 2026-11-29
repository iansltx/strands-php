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
 *   Offload::truncate(OffloadTarget::ToolResults, new TruncateConfig(previewTokens: 750))->when(threshold: 1500);
 *   Offload::summarize(OffloadTarget::Any)->when(utilization: 0.85, preserveRecent: 2);
 *   Offload::drop(OffloadTarget::ToolResultErrors)->when(threshold: 500);
 */
final class Offload
{
    private function __construct()
    {
    }

    /** Drop matching content from the context window entirely. */
    public static function drop(OffloadTarget|OffloadToolFilter $target): DropStrategy
    {
        return new DropStrategy($target);
    }

    /** Replace oversized content with a preview. */
    public static function truncate(
        OffloadTarget|OffloadToolFilter $target,
        ?TruncateConfig $config = null,
    ): TruncateStrategy {
        return new TruncateStrategy($target, $config);
    }

    /** Replace oversized content with an LLM-generated summary. */
    public static function summarize(
        OffloadTarget|OffloadToolFilter $target,
        ?SummarizeConfig $config = null,
    ): SummarizeStrategy {
        return new SummarizeStrategy($target, $config);
    }

    /** @param 'toolSpecs'|list<string> $target */
    public static function defer(string|array $target = 'toolSpecs'): DeferredToolLoadingStrategy
    {
        return new DeferredToolLoadingStrategy($target);
    }
}
