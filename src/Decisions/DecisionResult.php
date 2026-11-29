<?php

declare(strict_types=1);

namespace Strands\Decisions;

use Strands\Models\Usage;

final readonly class DecisionResult
{
    /** @param array<array-key, bool|string|Uncertain> $answers */
    public function __construct(
        public array $answers,
        public DecisionMetadata $metadata,
        public ?Usage $usage = null,
    ) {
    }
}
