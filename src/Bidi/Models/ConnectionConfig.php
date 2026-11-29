<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

final readonly class ConnectionConfig
{
    public function __construct(
        public ?float $restartAfterSeconds = null,
        public bool $autoRestart = true,
        public float $warningLeadSeconds = 10.0,
        public float $turnBoundaryTimeoutSeconds = 10.0,
    ) {
        if (
            ($restartAfterSeconds !== null && !is_finite($restartAfterSeconds))
            || !is_finite($warningLeadSeconds) || $warningLeadSeconds < 0
            || !is_finite($turnBoundaryTimeoutSeconds) || $turnBoundaryTimeoutSeconds < 0
        ) {
            throw new \InvalidArgumentException('Bidi connection delays must be finite and warning and turn waits must be nonnegative.');
        }
    }
}
