<?php

declare(strict_types=1);

namespace Strands\ContextManager\Strategies;

use Strands\Agent\Agent;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\OffloadPlaceholder;
use Strands\Messages\ContentBlock;

/** Drop strategy — replaces matching content with a [Dropped] marker. */
final class DropStrategy extends BaseOffloadStrategy
{
    protected const string METHOD = 'drop';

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

    protected function makeRemovalMarker(int $tokens): string
    {
        return OffloadPlaceholder::droppedMessages($tokens);
    }

    protected function previewBlock(
        ContentBlock $block,
        int $tokens,
        Agent $agent,
        ?string $toolName,
    ): array {
        return ['preview' => OffloadPlaceholder::dropped($tokens, OffloadPlaceholder::mediaKind($block)), 'kept' => []];
    }
}
