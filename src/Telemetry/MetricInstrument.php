<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class MetricInstrument
{
    public function __construct(
        private Meter $meter,
        private MetricKind $kind,
        public string $name,
    ) {
        if ($this->name === '') {
            throw new \InvalidArgumentException('Metric instrument name cannot be empty.');
        }
    }

    public function kind(): MetricKind
    {
        return $this->kind;
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function add(int|float $value = 1, array $attributes = []): void
    {
        $this->meter->increment($this->name, $value, $attributes);
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function record(int|float $value, array $attributes = []): void
    {
        $this->meter->record($this->name, $value, $attributes);
    }
}
