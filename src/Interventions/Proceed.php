<?php

declare(strict_types=1);

namespace Strands\Interventions;

final readonly class Proceed
{
    public function __construct(public ?string $reason = null)
    {
    }
}
