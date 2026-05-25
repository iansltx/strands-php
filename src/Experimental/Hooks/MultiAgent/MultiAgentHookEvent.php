<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks\MultiAgent;

abstract class MultiAgentHookEvent
{
    /** @param array<string, mixed> $state */
    public function __construct(public readonly object $target, public readonly array $state = [])
    {
    }

    public function shouldReverseCallbacks(): bool
    {
        return false;
    }
}
