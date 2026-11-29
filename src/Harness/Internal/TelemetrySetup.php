<?php

declare(strict_types=1);

namespace Strands\Harness\Internal;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Strands\Models\CooperativeHttpHandler;
use Strands\Telemetry\CompositeTelemetryExporter;
use Strands\Telemetry\ConsoleTelemetryExporter;
use Strands\Telemetry\ExportingTracer;
use Strands\Telemetry\OtlpHttpTelemetryExporter;
use Strands\Telemetry\StrandsTelemetry;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Telemetry\TelemetryExporter;

/** @internal */
final class TelemetrySetup
{
    /** @var array<string, true> */
    private static array $reportedExporters = [];

    public static function telemetry(): ?Telemetry
    {
        $existing = StrandsTelemetry::explicitlyConfiguredTelemetry();
        if ($existing !== null) {
            return $existing;
        }

        $requested = array_unique(array_map(trim(...), explode(',', strtolower(getenv('OTEL_TRACES_EXPORTER') ?: ''))));
        if (in_array('none', $requested, true)) {
            return null;
        }
        $exporters = self::exporters($requested);
        if ($exporters === []) {
            return null;
        }

        $resource = OtlpHttpTelemetryExporter::headersFromEnvironment(getenv('OTEL_RESOURCE_ATTRIBUTES') ?: '');
        $serviceName = trim(getenv('OTEL_SERVICE_NAME') ?: '') ?: (($resource['service.name'] ?? '') ?: 'strands-agents');
        unset($resource['service.name']);
        $config = new TelemetryConfig(serviceName: $serviceName, attributes: ['telemetry.sdk.language' => 'php'] + $resource);
        $telemetry = Telemetry::create($config);
        $exporter = count($exporters) === 1 ? $exporters[0] : new CompositeTelemetryExporter($exporters);
        $configured = new Telemetry(
            $config,
            new ExportingTracer(null, $exporter, $config->resource()),
            $telemetry->meter,
        );
        StrandsTelemetry::setTelemetry($configured);

        return $configured;
    }

    /**
     * @param array<int, string> $requested
     * @return list<TelemetryExporter>
     */
    private static function exporters(array $requested): array
    {
        $exporters = [];
        foreach ($requested as $exporter) {
            switch ($exporter) {
                case 'otlp':
                    $exporters[] = new OtlpHttpTelemetryExporter(new Client([
                        'handler' => HandlerStack::create(new CooperativeHttpHandler()),
                        'timeout' => 10.0,
                        'connect_timeout' => 5.0,
                    ]));
                    break;
                case 'console':
                    $exporters[] = new ConsoleTelemetryExporter();
                    break;
                case '':
                    break;
                default:
                    if (!isset(self::$reportedExporters[$exporter])) {
                        self::$reportedExporters[$exporter] = true;
                        error_log(sprintf('Unsupported OTEL_TRACES_EXPORTER value "%s". Supported values are otlp, console, and none.', $exporter));
                    }
            }
        }

        return $exporters;
    }
}
