<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Models\Usage;

final readonly class ModelUsage
{
    public function __construct(
        public ?string $providerName,
        public ?string $modelId,
        public Usage $usage,
    ) {
    }
}
