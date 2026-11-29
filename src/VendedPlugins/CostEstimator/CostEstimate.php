<?php

declare(strict_types=1);

namespace Strands\VendedPlugins\CostEstimator;

final readonly class CostEstimate implements \JsonSerializable
{
    /** @param list<ModelCostEstimate> $models */
    public function __construct(public ?float $totalUsd, public array $models)
    {
    }

    /** @return list<ModelCostEstimate> */
    public function unpriced(): array
    {
        return array_values(array_filter($this->models, static fn (ModelCostEstimate $model): bool => $model->costUsd === null));
    }

    /** @return array{totalUsd: ?float, models: list<ModelCostEstimate>} */
    public function jsonSerialize(): array
    {
        return ['totalUsd' => $this->totalUsd, 'models' => $this->models];
    }
}
