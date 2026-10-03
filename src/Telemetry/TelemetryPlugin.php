<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Agent\Agent;
use Strands\Models\Model;
use Strands\Plugins\RuntimePlugin;
use Strands\Plugins\Plugin;

final readonly class TelemetryPlugin implements Plugin, RuntimePlugin
{
    private Telemetry $telemetry;
    private string $pluginName;

    public function __construct(
        ?Telemetry $telemetry = null,
        string $pluginName = "telemetry",
    ) {
        $this->telemetry = $telemetry ?? Telemetry::inMemory();
        $this->pluginName = $pluginName;
    }

    /** @param callable(): int|null $clock */
    public static function inMemory(
        ?TelemetryConfig $config = null,
        ?callable $clock = null,
        string $pluginName = "telemetry",
    ): self {
        return new self(Telemetry::inMemory($config, $clock), $pluginName);
    }

    /**
     * @param array<string, bool|int|float|string|null> $attributes
     */
    public static function forService(
        string $serviceName,
        array $attributes = [],
        ?Tracer $tracer = null,
        ?Meter $meter = null,
        string $pluginName = "telemetry",
    ): self {
        return new self(
            Telemetry::forService($serviceName, $attributes, $tracer, $meter),
            $pluginName,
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
        string $pluginName = "telemetry",
    ): self {
        return new self(
            Telemetry::disabled($serviceName, $attributes, $tracer, $meter),
            $pluginName,
        );
    }

    public function name(): string
    {
        return $this->pluginName;
    }

    public function telemetry(): Telemetry
    {
        return $this->telemetry;
    }

    public function initialize(Agent $agent): void
    {
        if ($this->telemetry->config->enabled) {
            $agent->addHookProvider(new TelemetryHooks($this->telemetry));
        }
    }

    public function decorateModel(Model $model): Model
    {
        if ($model instanceof TelemetryModel) {
            return $model;
        }

        return new TelemetryModel($model, $this->telemetry);
    }
}
