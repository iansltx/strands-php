<?php

declare(strict_types=1);

namespace Strands\VendedPlugins\CostEstimator;

/** Standard USD rates per million tokens for one model. */
final readonly class ModelPrice implements \JsonSerializable
{
    public function __construct(
        public string $modelId,
        public float $inputPerMillion,
        public float $outputPerMillion,
        public ?float $cacheReadPerMillion = null,
        public ?float $cacheWritePerMillion = null,
        public ?string $providerName = null,
    ) {
        if ($modelId === '') {
            throw new \InvalidArgumentException('A price requires a model ID.');
        }
        foreach ([$inputPerMillion, $outputPerMillion, $cacheReadPerMillion, $cacheWritePerMillion] as $rate) {
            if ($rate !== null && (!is_finite($rate) || $rate < 0)) {
                throw new \InvalidArgumentException('Model token rates must be finite and non-negative.');
            }
        }
    }

    /** @return array<string, string|float|null> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
