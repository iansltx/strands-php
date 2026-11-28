<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class ModelLimits
{
    public function __construct(
        public ?int $contextWindow = null,
        public ?int $maxOutputTokens = null,
    ) {
    }
}
