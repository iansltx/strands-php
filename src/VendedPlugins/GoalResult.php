<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

/**
 * Aggregate result of a goal run, exposed via GoalLoop::lastResult().
 *
 * Ported from the upstream `GoalResult` dataclass.
 */
final readonly class GoalResult
{
    /** @param list<GoalAttempt> $attempts */
    public function __construct(
        public bool $passed,
        public GoalStopReason $stopReason,
        public array $attempts = [],
    ) {
    }
}
