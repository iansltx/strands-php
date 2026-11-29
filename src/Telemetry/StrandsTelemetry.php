<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Psr\Http\Client\ClientInterface;

/**
 * @method static Tracer get_tracer()
 * @method static Meter get_meter()
 * @method static MetricsClient metrics_client()
 */
final class StrandsTelemetry
{
    private static ?Telemetry $globalTelemetry = null;

    private static bool $explicitlyConfigured = false;

    private static ?TelemetryResource $globalResource = null;

    private static ?TelemetryPropagator $globalPropagator = null;

    private Telemetry $baseTelemetry;

    private Telemetry $telemetry;

    private TelemetryResource $resource;

    private TelemetryPropagator $propagator;

    /** @var list<TelemetryExporter> */
    private array $exporters = [];

    public function __construct(?Telemetry $telemetry = null)
    {
        $this->baseTelemetry = $telemetry ?? Telemetry::create();
        $this->telemetry = $this->baseTelemetry;
        $this->resource = $this->baseTelemetry->resource();
        $this->propagator = new TraceContextPropagator();
        self::$globalPropagator = $this->propagator;
        self::setTelemetry($this->telemetry);
    }

    public static function configure(
        ?TelemetryConfig $config = null,
        ?Tracer $tracer = null,
        ?Meter $meter = null,
    ): self {
        return new self(Telemetry::create($config, $tracer, $meter));
    }

    public static function setTelemetry(Telemetry $telemetry): void
    {
        self::$explicitlyConfigured = true;
        self::installTelemetry($telemetry);
    }

    /** @internal Reading the default telemetry does not install a host configuration. */
    public static function explicitlyConfiguredTelemetry(): ?Telemetry
    {
        return self::$explicitlyConfigured ? self::$globalTelemetry : null;
    }

    private static function installTelemetry(Telemetry $telemetry): void
    {
        self::$globalTelemetry = $telemetry;
        self::$globalResource = $telemetry->resource();
        self::$globalPropagator ??= new TraceContextPropagator();
        MetricsClient::instance($telemetry->meter);
    }

    public static function telemetry(): Telemetry
    {
        if (!self::$globalTelemetry instanceof Telemetry) {
            self::installTelemetry(Telemetry::create());
        }

        if (!self::$globalTelemetry instanceof Telemetry) {
            throw new \LogicException("Unable to initialize telemetry facade.");
        }

        return self::$globalTelemetry;
    }

    public static function getTracer(): Tracer
    {
        return self::telemetry()->tracer;
    }

    public static function getMeter(): Meter
    {
        return self::telemetry()->meter;
    }

    public static function metricsClient(): MetricsClient
    {
        return MetricsClient::instance(self::telemetry()->meter);
    }

    public static function getResource(): TelemetryResource
    {
        return self::$globalResource ?? self::telemetry()->resource();
    }

    public static function getPropagator(): TelemetryPropagator
    {
        return self::$globalPropagator ?? new TraceContextPropagator();
    }

    /** @param list<mixed> $arguments */
    public static function __callStatic(string $name, array $arguments): mixed
    {
        unset($arguments);

        return match ($name) {
            "get_tracer" => self::getTracer(),
            "get_meter" => self::getMeter(),
            "metrics_client" => self::metricsClient(),
            "get_resource" => self::getResource(),
            "get_propagator" => self::getPropagator(),
            default => throw new \BadMethodCallException(
                sprintf('Unknown telemetry helper "%s".', $name),
            ),
        };
    }

    public function configuredTelemetry(): Telemetry
    {
        return $this->telemetry;
    }

    public function configuredResource(): TelemetryResource
    {
        return $this->resource;
    }

    public function configuredPropagator(): TelemetryPropagator
    {
        return $this->propagator;
    }

    /** @return list<TelemetryExporter> */
    public function exporters(): array
    {
        return $this->exporters;
    }

    /** @param mixed ...$options */
    public function setupConsoleExporter(mixed ...$options): self
    {
        $parsed = $this->parseOptions($options);
        $writer = $parsed["writer"] ?? null;
        if ($writer !== null && !is_callable($writer)) {
            throw new \InvalidArgumentException(
                "Console writer must be callable.",
            );
        }

        $this->exporters[] = new ConsoleTelemetryExporter(
            is_callable($writer) ? $writer : null,
        );

        return $this->applyExporters();
    }

    /** @param mixed ...$options */
    public function setupOtlpExporter(mixed ...$options): self
    {
        $parsed = $this->parseOptions($options);
        $client = $parsed["client"] ?? null;
        if ($client !== null && !$client instanceof ClientInterface) {
            throw new \InvalidArgumentException(
                "OTLP client must implement PSR ClientInterface.",
            );
        }

        $endpoint = $parsed["endpoint"] ?? null;
        if ($endpoint !== null && !is_string($endpoint)) {
            throw new \InvalidArgumentException(
                "OTLP endpoint must be a string.",
            );
        }

        $this->exporters[] = new OtlpHttpTelemetryExporter(
            client: $client instanceof ClientInterface ? $client : null,
            endpoint: is_string($endpoint) ? $endpoint : null,
            headers: $this->stringMap($parsed["headers"] ?? []),
            throwOnFailure: $this->boolOption($parsed, "throwOnFailure"),
        );

        return $this->applyExporters();
    }

    /** @param mixed ...$options */
    public function setupMeter(
        bool $enableConsoleExporter = false,
        bool $enableOtlpExporter = false,
        mixed ...$options,
    ): self {
        $parsed = $this->parseOptions($options);

        if ($enableConsoleExporter) {
            $writer = $parsed["writer"] ?? null;
            if ($writer !== null && !is_callable($writer)) {
                throw new \InvalidArgumentException(
                    "Console writer must be callable.",
                );
            }
            $this->exporters[] = new ConsoleTelemetryExporter(
                is_callable($writer) ? $writer : null,
            );
        }

        if ($enableOtlpExporter) {
            $client = $parsed["client"] ?? null;
            if ($client !== null && !$client instanceof ClientInterface) {
                throw new \InvalidArgumentException(
                    "OTLP client must implement PSR ClientInterface.",
                );
            }
            $endpoint = $parsed["endpoint"] ?? null;
            if ($endpoint !== null && !is_string($endpoint)) {
                throw new \InvalidArgumentException(
                    "OTLP endpoint must be a string.",
                );
            }

            $this->exporters[] = new OtlpHttpTelemetryExporter(
                client: $client instanceof ClientInterface ? $client : null,
                endpoint: is_string($endpoint) ? $endpoint : null,
                headers: $this->stringMap($parsed["headers"] ?? []),
                throwOnFailure: $this->boolOption($parsed, "throwOnFailure"),
            );
        }

        if (($parsed["exporter"] ?? null) instanceof TelemetryExporter) {
            $this->exporters[] = $parsed["exporter"];
        }

        return $this->applyExporters();
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function setupResource(
        ?string $serviceName = null,
        array $attributes = [],
    ): self {
        $this->resource = $this->resource->merge($attributes, $serviceName);
        $this->baseTelemetry = $this->baseTelemetry->withConfig(
            new TelemetryConfig(
                enabled: $this->baseTelemetry->config->enabled,
                serviceName: $this->resource->serviceName,
                attributes: $this->resource->attributes,
            ),
        );

        return $this->applyExporters();
    }

    public function setupPropagator(
        ?TelemetryPropagator $propagator = null,
    ): self {
        $this->propagator = $propagator ?? new TraceContextPropagator();
        self::$globalPropagator = $this->propagator;

        return $this;
    }

    /**
     * @param array<string, string> $carrier
     * @return array<string, string>
     */
    public function injectTraceContext(
        TelemetryContext $context,
        array $carrier = [],
    ): array {
        return $this->propagator->inject($context, $carrier);
    }

    /** @param array<string, string> $carrier */
    public function extractTraceContext(array $carrier): ?TelemetryContext
    {
        return $this->propagator->extract($carrier);
    }

    private function applyExporters(): self
    {
        if ($this->exporters === []) {
            $this->telemetry = $this->baseTelemetry;
            self::setTelemetry($this->telemetry);

            return $this;
        }

        $exporter =
            count($this->exporters) === 1
                ? $this->exporters[0]
                : new CompositeTelemetryExporter($this->exporters);

        $this->telemetry = new Telemetry(
            config: $this->baseTelemetry->config,
            tracer: new ExportingTracer(
                $this->baseTelemetry->tracer,
                $exporter,
                $this->resource,
            ),
            meter: new ExportingMeter(
                $this->baseTelemetry->meter,
                $exporter,
                $this->resource,
            ),
        );
        self::setTelemetry($this->telemetry);
        self::$globalResource = $this->resource;

        return $this;
    }

    /**
     * @param array<int|string, mixed> $options
     * @return array<string, mixed>
     */
    private function parseOptions(array $options): array
    {
        $parsed = [];
        foreach ($options as $key => $value) {
            if (is_string($key)) {
                $parsed[$key] = $value;
                continue;
            }

            if ($value instanceof ClientInterface) {
                $parsed["client"] = $value;
            } elseif ($value instanceof TelemetryExporter) {
                $parsed["exporter"] = $value;
            } elseif ($value instanceof TelemetryResource) {
                $parsed["resource"] = $value;
            } elseif (is_callable($value)) {
                $parsed["writer"] = $value;
            } elseif (is_string($value)) {
                $parsed["endpoint"] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $optionKey => $optionValue) {
                    if (is_string($optionKey)) {
                        $parsed[$optionKey] = $optionValue;
                    }
                }
            }
        }

        if (($parsed["resource"] ?? null) instanceof TelemetryResource) {
            $this->resource = $parsed["resource"];
        }

        return $parsed;
    }

    /** @param array<string, mixed> $options */
    private function boolOption(array $options, string $key): bool
    {
        $snakeKey = strtolower(
            (string) preg_replace("/(?<!^)[A-Z]/", '_$0', $key),
        );
        $value = $options[$key] ?? ($options[$snakeKey] ?? false);

        return is_bool($value)
            ? $value
            : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /** @return array<string, string> */
    private function stringMap(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (!is_array($value)) {
            throw new \InvalidArgumentException("Headers must be an array.");
        }

        $strings = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException(
                    "Header names must be strings.",
                );
            }
            if (!is_scalar($item)) {
                throw new \InvalidArgumentException(
                    "Header values must be scalar.",
                );
            }

            $strings[$key] = (string) $item;
        }

        return $strings;
    }
}
