<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks\MultiAgent;

final class AfterNodeCallEvent extends MultiAgentHookEvent
{
    /** @param array<string, mixed> $state */
    public function __construct(
        object $target,
        public readonly string $nodeId,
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
