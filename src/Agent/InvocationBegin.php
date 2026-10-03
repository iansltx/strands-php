<?php

declare(strict_types=1);

namespace Strands\Agent;

final readonly class InvocationBegin
{
    public function __construct(
        public ?InflightInvocation $waitingOn,
        public mixed $registeredToken,
        public bool $lockAcquired,
    ) {
    }
}
