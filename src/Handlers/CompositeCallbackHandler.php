<?php

declare(strict_types=1);

namespace Strands\Handlers;

final class CompositeCallbackHandler implements CallbackHandler
{
    /** @var list<CallbackHandler> */
    private array $handlers;

    public function __construct(CallbackHandler ...$handlers)
    {
        $this->handlers = array_values($handlers);
    }

    public function __invoke(object $event): void
    {
        foreach ($this->handlers as $handler) {
            $handler($event);
        }
    }
}
