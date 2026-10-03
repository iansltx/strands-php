<?php

declare(strict_types=1);

namespace Strands\Models\Routing;

final readonly class RoutingAttempt
{
    public function __construct(
        public RoutingCandidate $candidate,
        public ?\Throwable $exception = null,
    ) {
    }
}
