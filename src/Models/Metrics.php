<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class Metrics implements \JsonSerializable
{
    public function __construct(public float $latencyMs)
    {
    }

    /** @return array{latencyMs: float} */
    public function toArray(): array
    {
        return ['latencyMs' => $this->latencyMs];
    }

    /** @return array{latencyMs: float} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
