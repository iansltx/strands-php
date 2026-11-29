<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Models\Model;
use Strands\Plugins\ModelDecorator;

final readonly class Telemetry
{
    /** @var \WeakMap<TelemetryContext, Model> */
    private \WeakMap $modelSpans;

    public function __construct(
        public TelemetryConfig $config,
        public Tracer $tracer,
        public Meter $meter,
    ) {
        $this->modelSpans = new \WeakMap();
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function startSpan(string $name, array $attributes = []): ContextualSpan
    {
        return (new ContextualTracer($this->tracer, $this->config))->startSpan($name, $attributes);
    }

    /**
     * @internal
     * @param array<string, bool|int|float|string|null> $attributes
     */
    public function startChatSpan(Model $model, array $attributes): ContextualSpan
    {
        $span = $this->startSpan('chat', $attributes);
        if ($this->config->usageOnModelSpansOnly) {
            $this->modelSpans[$span->context] = $model;
        }

        return $span;
    }

    /** @internal */
    public function hasActiveChatSpan(Model $model): bool
    {
        $context = CurrentContext::current();
        $owner = $context === null ? null : ($this->modelSpans[$context] ?? null);
        while ($owner instanceof ModelDecorator && $owner !== $model) {
            $owner = $owner->innerModel();
        }

        return $owner === $model;
    }

    public static function create(
        ?TelemetryConfig $config = null,
        ?Tracer $tracer = null,
        ?Meter $meter = null,
    ): self {
        return new self(
            config: $config ?? new TelemetryConfig(),
            tracer: $tracer ?? new InMemoryTracer(),
            meter: $meter ?? new InMemoryMeter(),
        );
    }

    /**
     * @param array<string, bool|int|float|string|null> $attributes
     */
    public static function forService(
        string $serviceName,
        array $attributes = [],
        ?Tracer $tracer = null,
        ?Meter $meter = null,
    ): self {
        return self::create(
            new TelemetryConfig(
                serviceName: $serviceName,
                attributes: $attributes,
            ),
            $tracer,
            $meter,
        );
    }

    /**
     * @param array<string, bool|int|float|string|null> $attributes
     */
    public static function disabled(
        string $serviceName = "strands-php",
        array $attributes = [],
        ?Tracer $tracer = null,
        ?Meter $meter = null,
    ): self {
        return self::create(
            new TelemetryConfig(
                enabled: false,
                serviceName: $serviceName,
                attributes: $attributes,
            ),
            $tracer,
            $meter,
        );
    }

    /** @param callable(): int|null $clock */
    public static function inMemory(
        ?TelemetryConfig $config = null,
        ?callable $clock = null,
    ): self {
        return new self(
            config: $config ?? new TelemetryConfig(),
            tracer: new InMemoryTracer($clock),
            meter: new InMemoryMeter(),
        );
    }

    public static function setGlobal(self $telemetry): void
    {
        StrandsTelemetry::setTelemetry($telemetry);
    }

    public static function current(): self
    {
        return StrandsTelemetry::telemetry();
    }

    public static function getTracer(): Tracer
    {
        return StrandsTelemetry::getTracer();
    }

    public static function getMeter(): Meter
    {
        return StrandsTelemetry::getMeter();
    }

    public static function metricsClient(): MetricsClient
    {
        return StrandsTelemetry::metricsClient();
    }

    public function plugin(string $pluginName = "telemetry"): TelemetryPlugin
    {
        return new TelemetryPlugin($this, $pluginName);
    }

    public function resource(): TelemetryResource
    {
        return $this->config->resource();
    }

    public function withConfig(TelemetryConfig $config): self
    {
        return new self($config, $this->tracer, $this->meter);
    }

    public function withServiceName(string $serviceName): self
    {
        return $this->withConfig(
            new TelemetryConfig(
                enabled: $this->config->enabled,
                serviceName: $serviceName,
                attributes: $this->config->attributes,
                unredactedAttributes: $this->config->unredactedAttributes,
                baggageProcessor: $this->config->baggageProcessor,
            ),
        );
    }

    /**
     * @param array<string, bool|int|float|string|null> $attributes
     */
    public function withAttributes(array $attributes): self
    {
        return $this->withConfig(
            new TelemetryConfig(
                enabled: $this->config->enabled,
                serviceName: $this->config->serviceName,
                attributes: $attributes,
                unredactedAttributes: $this->config->unredactedAttributes,
                baggageProcessor: $this->config->baggageProcessor,
            ),
        );
    }
}
