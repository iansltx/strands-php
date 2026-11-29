<?php

declare(strict_types=1);

namespace Strands\Decisions;

final readonly class DecisionMetadata
{
    /**
     * @param array<array-key, array<array-key, float>>|null $probabilities
     * @param array<array-key, float>|null $confidence
     */
    public function __construct(
        public float $latencyMs,
        public ?string $providerName = null,
        public ?string $modelId = null,
        public ?array $probabilities = null,
        public ?array $confidence = null,
    ) {
    }
}
