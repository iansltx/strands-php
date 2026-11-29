<?php

declare(strict_types=1);

namespace Strands\VendedPlugins\CostEstimator;

use Strands\Models\Usage;

final readonly class ModelCostEstimate implements \JsonSerializable
{
    public function __construct(
        public ?string $providerName,
        public ?string $modelId,
        public Usage $usage,
        public ?float $costUsd,
        public ?ModelPrice $price,
        public ?string $priceSource,
    ) {
    }

    /** @return array<string, string|float|Usage|ModelPrice|null> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
