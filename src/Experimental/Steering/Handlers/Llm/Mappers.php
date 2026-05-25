<?php

declare(strict_types=1);

namespace Strands\Experimental\Steering\Handlers\Llm;

use Strands\Experimental\Steering\Core\SteeringAction;
use Strands\Experimental\Steering\Core\SteeringContext;
use Strands\VendedPlugins\Steering;

final class Mappers
{
    /** @param list<SteeringAction> $actions */
    public static function actionsToSteering(array $actions, SteeringContext $context = new SteeringContext()): Steering
    {
        foreach ($actions as $action) {
            if (!$action instanceof SteeringAction) {
                throw new \InvalidArgumentException('actionsToSteering expects SteeringAction instances.');
            }
        }

        return new Steering(
            rules: array_map(static fn(SteeringAction $action): \Strands\VendedPlugins\SteeringRule => $action->toRule(), $actions),
            context: $context->all(),
        );
    }
}
