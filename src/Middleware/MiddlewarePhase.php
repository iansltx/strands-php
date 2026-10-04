<?php

declare(strict_types=1);

namespace Strands\Middleware;

/**
 * Middleware phase discriminator carried by the phase sub-tokens.
 *
 * Port of strands-python's registry ``_PHASE_ORDER``: handlers compose in input (0), output
 * (1), wrap (2) order with a stable sort, so registration order within a phase is preserved.
 */
enum MiddlewarePhase: string
{
    case Input = 'input';

    case Output = 'output';

    case Wrap = 'wrap';

    /**
     * Sort order used when composing a chain: input handlers run outermost (they see the
     * original context), output handlers transform the stage result next, and wrap handlers
     * sit innermost, wrapping the terminal.
     */
    public function order(): int
    {
        return match ($this) {
            self::Input => 0,
            self::Output => 1,
            self::Wrap => 2,
        };
    }
}
