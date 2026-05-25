<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks\MultiAgent;

final class AfterMultiAgentInvocationEvent extends MultiAgentHookEvent
{
    public function __construct(
        object $target,
        public readonly mixed $result = null,
        public readonly ?\Throwable $exception = null,
        array $state = [],
    ) {
        parent::__construct($target, $state);
    }

    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
