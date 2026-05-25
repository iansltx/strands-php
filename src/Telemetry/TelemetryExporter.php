<?php

declare(strict_types=1);

namespace Strands\Telemetry;

interface TelemetryExporter
{
    public function exportSpan(
        SpanRecord $span,
        TelemetryResource $resource,
    ): void;

    public function exportMetric(
        MetricRecord $metric,
        TelemetryResource $resource,
    ): void;
}
