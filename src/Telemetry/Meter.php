<?php

declare(strict_types=1);

namespace Strands\Telemetry;

interface Meter
{
    /** @param array<string, bool|int|float|string|null> $attributes */
    public function increment(
        string $name,
        int|float $value = 1,
        array $attributes = [],
    ): void;

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function record(
        string $name,
        int|float $value,
        array $attributes = [],
    ): void;
}
