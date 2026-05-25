<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Models\Usage;

final class EventLoopCycleMetric implements \JsonSerializable
{
    public Usage $usage;

    public function __construct(
        public string $eventLoopCycleId,
        ?Usage $usage = null,
    ) {
        $this->usage = $usage ?? new Usage();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'event_loop_cycle_id' => $this->eventLoopCycleId,
            'usage' => $this->usage->toArray(),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
