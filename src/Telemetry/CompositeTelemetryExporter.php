<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class CompositeTelemetryExporter implements TelemetryExporter
{
    /** @var list<TelemetryExporter> */
    private array $exporters;

    /** @param list<TelemetryExporter> $exporters */
    public function __construct(array $exporters)
    {
        foreach ($exporters as $exporter) {
            if (!$exporter instanceof TelemetryExporter) {
                throw new \InvalidArgumentException(
                    "Exporters must implement TelemetryExporter.",
                );
            }
        }

        $this->exporters = array_values($exporters);
    }

    public function exportSpan(
        SpanRecord $span,
        TelemetryResource $resource,
    ): void {
        foreach ($this->exporters as $exporter) {
            $exporter->exportSpan($span, $resource);
        }
    }

    public function exportMetric(
        MetricRecord $metric,
        TelemetryResource $resource,
    ): void {
        foreach ($this->exporters as $exporter) {
            $exporter->exportMetric($metric, $resource);
        }
    }
}
