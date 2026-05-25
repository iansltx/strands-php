<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class ExportingMeter implements Meter
{
    public function __construct(
        private Meter $delegate,
        private TelemetryExporter $exporter,
        private TelemetryResource $resource,
    ) {
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function increment(
        string $name,
        int|float $value = 1,
        array $attributes = [],
    ): void {
        $this->delegate->increment($name, $value, $attributes);
        $this->exporter->exportMetric(
            new MetricRecord(
                MetricKind::Counter,
                $name,
                $value,
                $attributes,
            ),
            $this->resource,
        );
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function record(
        string $name,
        int|float $value,
        array $attributes = [],
    ): void {
        $this->delegate->record($name, $value, $attributes);
        $this->exporter->exportMetric(
            new MetricRecord(
                MetricKind::Histogram,
                $name,
                $value,
                $attributes,
            ),
            $this->resource,
        );
    }
}
