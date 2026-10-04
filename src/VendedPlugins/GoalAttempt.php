<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

/**
 * Single attempt summary preserved on the aggregate goal result.
 *
 * Ported from the upstream `GoalAttempt` dataclass.
 */
final readonly class GoalAttempt
{
    public function __construct(
        public int $attempt,
        public bool $passed,
        public ?string $feedback = null,
    ) {
    }
}
