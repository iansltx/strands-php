<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Models\Metrics;
use Strands\Models\Usage;

/** Optional accounting surface; custom run-result implementations need not implement it. */
interface MultiAgentAccounting
{
    public function accumulatedUsage(): Usage;

    public function accumulatedMetrics(): Metrics;

    public function executionCount(): int;

    public function executionTime(): int;
}
