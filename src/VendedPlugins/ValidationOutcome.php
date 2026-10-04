<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

/**
 * Outcome a validator returns.
 *
 * Ported from the upstream `ValidationOutcome` dataclass.
 */
final readonly class ValidationOutcome
{
    public function __construct(
        public bool $passed,
        public ?string $feedback = null,
    ) {
    }
}
