<?php

declare(strict_types=1);

namespace Strands\Runtime;

/**
 * Tag work before suspension; check immediately before publishing its result/error after a connection swap.
 * A fence rejects stale effects, not task execution: cancellation and joining still belong to the task owner.
 * @internal
 */
final class GenerationFence
{
    private int $generation = 0;

    public function current(): int
    {
        return $this->generation;
    }

    public function advance(): int
    {
        return ++$this->generation;
    }

    public function isCurrent(int $generation): bool
    {
        return $generation === $this->generation;
    }
}
