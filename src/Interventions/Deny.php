<?php

declare(strict_types=1);

namespace Strands\Interventions;

final readonly class Deny
{
    public function __construct(public string $reason)
    {
    }
}
