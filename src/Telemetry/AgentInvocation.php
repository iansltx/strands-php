<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Models\Usage;

final class AgentInvocation implements \JsonSerializable
{
    /** @var list<EventLoopCycleMetric> */
    public array $cycles;

    public Usage $usage;

    /** @param list<EventLoopCycleMetric> $cycles */
    public function __construct(array $cycles = [], ?Usage $usage = null)
    {
        $this->cycles = array_values($cycles);
        $this->usage = $usage ?? new Usage();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'usage' => $this->usage->toArray(),
            'cycles' => array_map(
                static fn (EventLoopCycleMetric $cycle): array => $cycle->toArray(),
                $this->cycles,
            ),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
