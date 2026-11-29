<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceRequest;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use Psr\Http\Client\ClientInterface;

final class OtlpHttpTelemetryExporter implements TelemetryExporter
{
    public const DEFAULT_ENDPOINT = "http://localhost:4318";
    private const string HTTP_JSON = 'http/json';
    private const string HTTP_PROTOBUF = 'http/protobuf';

    private ClientInterface $client;

    private string $endpoint;

    /** @var array<string, array<string, string>> */
    private array $headers = [];

    /** @var array<string, string> */
    private array $signalEndpoints = [];

    /** @var array<string, bool> */
    private array $protobuf = [];

    /** @var array<string, bool> */
    private array $gzip = [];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        ?ClientInterface $client = null,
        ?string $endpoint = null,
        array $headers = [],
        private readonly bool $throwOnFailure = false,
        ?string $protocol = null,
    ) {
        if ($protocol !== null && !in_array($protocol, [self::HTTP_JSON, self::HTTP_PROTOBUF], true)) {
            throw new \InvalidArgumentException('OTLP HTTP protocol must be http/json or http/protobuf.');
        }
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
            $configuredProtocol = getenv($prefix . '_PROTOCOL') ?: getenv('OTEL_EXPORTER_OTLP_PROTOCOL');
            $this->protobuf[$signal] = ($protocol ?? $configuredProtocol) === self::HTTP_PROTOBUF;
            $compression = getenv($prefix . '_COMPRESSION') ?: getenv('OTEL_EXPORTER_OTLP_COMPRESSION');
            $this->gzip[$signal] = $compression === 'gzip';
        }
    }

    public function exportSpan(
        SpanRecord $span,
        TelemetryResource $resource,
    ): void {
        $this->send("traces", [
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
        $this->send("metrics", [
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
    private function send(string $signal, array $payload): void
    {
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $headers = $this->headers[$signal];
            $headers['content-type'] = 'application/json';
            if ($this->protobuf[$signal]) {
                $message = $signal === 'traces' ? new ExportTraceServiceRequest() : new ExportMetricsServiceRequest();
                $message->mergeFromJsonString($body);
                $body = $message->serializeToString();
                $headers['content-type'] = 'application/x-protobuf';
            }
            if ($this->gzip[$signal]) {
                $body = gzencode($body);
                if ($body === false) {
                    throw new \RuntimeException('Unable to gzip the OTLP request.');
                }
                $headers['content-encoding'] = 'gzip';
            }
            $request = new Request('POST', $this->urlFor($signal), $headers, $body);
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
            "traceId" => $this->encodeTraceIdentifier($context->traceId),
            "spanId" => $this->encodeTraceIdentifier($context->spanId),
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
            $payload['parentSpanId'] = $this->encodeTraceIdentifier($context->parentSpanId);
        }

        return $payload;
    }

    private function encodeTraceIdentifier(string $hex): string
    {
        // OTLP/JSON uses hex for identifiers; the Protobuf JSON parser expects base64 for bytes fields.
        return $this->protobuf['traces'] ? base64_encode(pack('H*', $hex)) : $hex;
    }

    /** @return array<string, mixed> */
    private function metricToOtlp(MetricRecord $metric): array
    {
        $point = [
            "attributes" => $this->attributesToOtlp($metric->attributes),
            "timeUnixNano" => (string) (int) (microtime(true) * 1e9),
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
