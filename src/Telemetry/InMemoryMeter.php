<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final class InMemoryMeter implements Meter
{
    /** @var list<MetricRecord> */
    private array $measurements = [];

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function increment(
        string $name,
        int|float $value = 1,
        array $attributes = [],
    ): void {
        $this->add(MetricKind::Counter, $name, $value, $attributes);
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function record(
        string $name,
        int|float $value,
        array $attributes = [],
    ): void {
        $this->add(MetricKind::Histogram, $name, $value, $attributes);
    }

    /** @return list<MetricRecord> */
    public function measurements(): array
    {
        return $this->measurements;
    }

    public function sum(string $name): float
    {
        $sum = 0.0;
        foreach ($this->measurements as $measurement) {
            if ($measurement->name === $name) {
                $sum += (float) $measurement->value;
            }
        }

        return $sum;
    }

    public function reset(): void
    {
        $this->measurements = [];
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    private function add(
        MetricKind $kind,
        string $name,
        int|float $value,
        array $attributes,
    ): void {
        if ($name === '') {
            throw new \InvalidArgumentException('Metric name cannot be empty.');
        }

        $this->measurements[] = new MetricRecord(
            kind: $kind,
            name: $name,
            value: $value,
            attributes: $attributes,
        );
    }
}
