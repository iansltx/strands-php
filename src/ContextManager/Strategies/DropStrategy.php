<?php

declare(strict_types=1);

namespace Strands\ContextManager\Strategies;

use Strands\Agent\Agent;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\StashRefs;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;

/** Drop strategy — replaces matching content with a [Dropped] marker. */
final class DropStrategy extends BaseOffloadStrategy
{
    public const MARKER = '[Dropped]';

    public function name(): string
    {
        return 'offload:drop';
    }

    /** Return a new instance with the given conditions applied. */
    public function when(
        ?int $threshold = null,
        ?float $utilization = null,
        int|float|string|null $preserveRecent = null,
        int|string|null $blockThreshold = null,
        int|float|string|null $contextUtilization = null,
    ): static {
        return new static(
            $this->target,
            new OffloadConditions($threshold, $utilization, $preserveRecent ?? 0, $blockThreshold, $contextUtilization),
        );
    }

    protected function makeRemovalMarker(int $count): string
    {
        $word = $count === 1 ? 'message' : 'messages';

        return "[Dropped: {$count} {$word}]";
    }

    protected function replaceBlock(
        ContentBlock $block,
        int $tokens,
        Message $message,
        Agent $agent,
        array $stashRefs,
    ): ContentBlock {
        $marker = self::MARKER . StashRefs::formatStashRefs($stashRefs);
        if ($block instanceof ToolResultBlock) {
            return new ToolResultBlock($block->toolUseId, $block->status, [new TextBlock($marker)]);
        }

        return new TextBlock($marker);
    }
}
