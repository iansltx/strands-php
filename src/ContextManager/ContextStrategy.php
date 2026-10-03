<?php

declare(strict_types=1);

namespace Strands\ContextManager;

/**
 * A context reduction strategy. Strategies are applied in order during the
 * pipeline; each decides whether to act based on the current context state.
 */
interface ContextStrategy
{
    /** Stable identifier for logging and observability. */
    public function name(): string;

    /** Attempt to reduce context. Returns true when changes were made. */
    public function apply(ContextState $context): bool;
}
