<?php

declare(strict_types=1);

namespace Strands\VendedPlugins\CostEstimator;

/** Data for the agent stream's cost_estimate event. */
final readonly class CostEstimateEvent implements \JsonSerializable
{
    public function __construct(public CostEstimate $costEstimate, public ModelCostEstimate $modelCall)
    {
    }

    /** @return array{costEstimate: CostEstimate, modelCall: ModelCostEstimate} */
    public function jsonSerialize(): array
    {
        return ['costEstimate' => $this->costEstimate, 'modelCall' => $this->modelCall];
    }
}
