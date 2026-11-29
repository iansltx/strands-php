<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientInterface;

final class OtlpHttpTelemetryExporter implements TelemetryExporter
{
    public const DEFAULT_ENDPOINT = "http://localhost:4318";

    private ClientInterface $client;

    private string $endpoint;

    /** @var array<string, array<string, string>> */
    private array $headers = [];

    /** @var array<string, string> */
    private array $signalEndpoints = [];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        ?ClientInterface $client = null,
        ?string $endpoint = null,
        array $headers = [],
        private readonly bool $throwOnFailure = false,
    ) {
        $this->client = $client ?? new Client();

        $environmentEndpoint = getenv("OTEL_EXPORTER_OTLP_ENDPOINT");
        $configuredEndpoint = $endpoint;
        if ($configuredEndpoint === null || $configuredEndpoint === "") {
            $configuredEndpoint =
                is_string($environmentEndpoint) && $environmentEndpoint !== ""
                    ? $environmentEndpoint
                    : self::DEFAULT_ENDPOINT;
        }

        $this->endpoint = rtrim($configuredEndpoint, "/");
        $generalHeaders = array_change_key_case(self::headersFromEnvironment());
        foreach (['traces', 'metrics'] as $signal) {
            $prefix = 'OTEL_EXPORTER_OTLP_' . strtoupper($signal);
            $signalEndpoint = getenv($prefix . '_ENDPOINT');
            if (($endpoint === null || $endpoint === '') && is_string($signalEndpoint) && $signalEndpoint !== '') {
                $this->signalEndpoints[$signal] = $signalEndpoint;
            }
            $signalHeaders = self::headersFromEnvironment(getenv($prefix . '_HEADERS') ?: '');
            $this->headers[$signal] = array_replace($generalHeaders, array_change_key_case($signalHeaders), array_change_key_case($headers));
        }
    }

    public function exportSpan(
        SpanRecord $span,
        TelemetryResource $resource,
    ): void {
        $this->sendJson("traces", [
            "resourceSpans" => [
                [
                    "resource" => [
                        "attributes" => $this->attributesToOtlp(
                            $resource->otlpAttributes(),
                        ),
                    ],
                    "scopeSpans" => [
                        [
                            "scope" => ["name" => "strands-php"],
                            "spans" => [$this->spanToOtlp($span)],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function exportMetric(
        MetricRecord $metric,
        TelemetryResource $resource,
    ): void {
        $this->sendJson("metrics", [
            "resourceMetrics" => [
                [
                    "resource" => [
                        "attributes" => $this->attributesToOtlp(
                            $resource->otlpAttributes(),
                        ),
                    ],
                    "scopeMetrics" => [
                        [
                            "scope" => ["name" => "strands-php"],
                            "metrics" => [$this->metricToOtlp($metric)],
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @return array<string, string> */
    public static function headersFromEnvironment(?string $header = null): array
    {
        $header ??= getenv("OTEL_EXPORTER_OTLP_HEADERS") ?: "";
        if ($header === "") {
            return [];
        }

        $headers = [];
        foreach (explode(",", $header) as $pair) {
            $parts = explode("=", trim($pair), 2);
            if (count($parts) !== 2) {
                continue;
            }

            $name = rawurldecode(trim($parts[0]));
            $value = rawurldecode(trim($parts[1]));
            if ($name !== "") {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /** @param array<string, mixed> $payload */
    private function sendJson(string $signal, array $payload): void
    {
        $body = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );

        $request = new Request(
            "POST",
            $this->urlFor($signal),
            array_replace(["content-type" => "application/json"], $this->headers[$signal] ?? []),
            $body,
        );

        try {
            $response = $this->client->sendRequest($request);
        } catch (\Throwable $exception) {
            if ($this->throwOnFailure) {
                throw $exception;
            }

            return;
        }

        if ($response->getStatusCode() >= 400 && $this->throwOnFailure) {
            throw new \RuntimeException(
                sprintf(
                    "OTLP %s export failed with HTTP %d.",
                    $signal,
                    $response->getStatusCode(),
                ),
            );
        }
    }

    private function urlFor(string $signal): string
    {
        if (isset($this->signalEndpoints[$signal])) {
            return $this->signalEndpoints[$signal];
        }
        $suffix = "/v1/" . $signal;
        if (str_ends_with($this->endpoint, $suffix)) {
            return $this->endpoint;
        }

        if (str_ends_with($this->endpoint, "/v1/traces")) {
            return substr($this->endpoint, 0, -strlen("/traces")) .
                "/" .
                $signal;
        }

        if (str_ends_with($this->endpoint, "/v1/metrics")) {
            return substr($this->endpoint, 0, -strlen("/metrics")) .
                "/" .
                $signal;
        }

        return $this->endpoint . $suffix;
    }

    /**
     * @param array<string, bool|int|float|string|null> $attributes
     * @return list<array{key: string, value: array<string, bool|int|float|string>}>
     */
    private function attributesToOtlp(array $attributes): array
    {
        $otlp = [];
        foreach ($attributes as $key => $value) {
            if ($value === null) {
                continue;
            }

            $otlp[] = [
                "key" => $key,
                "value" => $this->valueToOtlp($value),
            ];
        }

        return $otlp;
    }

    /** @return array<string, bool|int|float|string> */
    private function valueToOtlp(bool|int|float|string $value): array
    {
        return match (true) {
            is_bool($value) => ["boolValue" => $value],
            is_int($value) => ["intValue" => (string) $value],
            is_float($value) => ["doubleValue" => $value],
            default => ["stringValue" => $value],
        };
    }

    /** @return array<string, mixed> */
    private function spanToOtlp(SpanRecord $span): array
    {
        $context = $span->context ?? TelemetryContext::create();
        $payload = [
            "name" => $span->name,
            "traceId" => $context->traceId,
            "spanId" => $context->spanId,
            "flags" => hexdec($context->traceFlags),
            "startTimeUnixNano" => (string) $span->startedAt,
            "endTimeUnixNano" => (string) ($span->endedAt ?? $span->startedAt),
            "attributes" => $this->attributesToOtlp($span->attributes),
            "events" => [
                ...array_map(fn (SpanEvent $event): array => [
                    "name" => $event->name,
                    "timeUnixNano" => (string) $event->time,
                    "attributes" => $this->attributesToOtlp($event->attributes),
                ], $span->events),
                ...array_map(fn (ExceptionEvent $event): array => [
                    "name" => "exception",
                    "timeUnixNano" => (string) ($span->endedAt ?? $span->startedAt),
                    "attributes" => $this->attributesToOtlp([
                        "exception.type" => $event->class,
                        "exception.message" => $event->message,
                        "exception.code" => $event->code,
                    ]),
                ], $span->exceptions),
            ],
        ];
        if ($context->parentSpanId !== null) {
            $payload['parentSpanId'] = $context->parentSpanId;
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function metricToOtlp(MetricRecord $metric): array
    {
        $point = [
            "attributes" => $this->attributesToOtlp($metric->attributes),
            "timeUnixNano" => (string) hrtime(true),
            "asDouble" => (float) $metric->value,
        ];

        if ($metric->kind === MetricKind::Counter) {
            return [
                "name" => $metric->name,
                "sum" => [
                    "aggregationTemporality" => 2,
                    "isMonotonic" => $metric->value >= 0,
                    "dataPoints" => [$point],
                ],
            ];
        }

        return [
            "name" => $metric->name,
            "gauge" => ["dataPoints" => [$point]],
        ];
    }
}
