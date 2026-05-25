<?php

declare(strict_types=1);

namespace Strands\Experimental\Steering\Core;

interface SteeringHandler
{
    /** @return list<SteeringAction> */
    public function handle(SteeringContext $context): array;
}
