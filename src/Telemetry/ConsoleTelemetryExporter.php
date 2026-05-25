<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class ConsoleTelemetryExporter implements TelemetryExporter
{
    /** @var \Closure(string): void */
    private \Closure $writer;

    public function __construct(
        ?callable $writer = null,
        private int $jsonFlags = JSON_UNESCAPED_SLASHES,
    ) {
        $this->writer = \Closure::fromCallable(
            $writer ?? static function (string $line): void {
                file_put_contents(
                    "php://stdout",
                    $line . PHP_EOL,
                    FILE_APPEND,
                );
            },
        );
    }

    public function exportSpan(
        SpanRecord $span,
        TelemetryResource $resource,
    ): void {
        $this->write("span", ["span" => $span->toArray()], $resource);
    }

    public function exportMetric(
        MetricRecord $metric,
        TelemetryResource $resource,
    ): void {
        $this->write("metric", ["metric" => $metric->toArray()], $resource);
    }

    /** @param array<string, mixed> $record */
    private function write(
        string $kind,
        array $record,
        TelemetryResource $resource,
    ): void {
        $payload = array_merge(
            ["kind" => $kind, "resource" => $resource->toArray()],
            $record,
        );

        $writer = $this->writer;
        $writer(
            json_encode(
                $payload,
                JSON_THROW_ON_ERROR | $this->jsonFlags,
            ),
        );
    }
}
