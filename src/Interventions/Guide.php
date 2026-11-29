<?php

declare(strict_types=1);

namespace Strands\Interventions;

final readonly class Guide
{
    public function __construct(public string $feedback, public ?string $reason = null)
    {
    }
}
