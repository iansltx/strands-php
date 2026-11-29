<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

final readonly class RiskDecision
{
    public function __construct(public bool $requiresApproval, public ?string $reason = null)
    {
    }
}
