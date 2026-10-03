<?php

declare(strict_types=1);

namespace Strands\Models\Routing;

interface RoutingStrategy
{
    /**
     * Return one of context.candidates, or null to decline.
     */
    public function select(RoutingContext $context): ?RoutingCandidate;
}
