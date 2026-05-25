<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks\MultiAgent;

final class BeforeNodeCallEvent extends MultiAgentHookEvent
{
    /** @param array<string, mixed> $state */
    public function __construct(
        object $target,
        public readonly string $nodeId,
        public readonly mixed $input = null,
        array $state = [],
    ) {
        parent::__construct($target, $state);
    }
}
