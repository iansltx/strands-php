<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Closure;

final readonly class SteeringContextCallback
{
    private Closure $callback;

    /**
     * @param class-string $eventClass
     * @param callable(object, SteeringContext): void $callback
     */
    public function __construct(
        public string $eventClass,
        callable $callback,
    ) {
        if ($this->eventClass === '') {
            throw new \InvalidArgumentException(
                'Steering context event class cannot be empty.',
            );
        }

        $this->callback = Closure::fromCallable($callback);
    }

    public function __invoke(object $event, SteeringContext $context): void
    {
        ($this->callback)($event, $context);
    }
}
