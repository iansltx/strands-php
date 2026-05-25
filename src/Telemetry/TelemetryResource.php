<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class TelemetryResource implements \JsonSerializable
{
    /** @param array<string, bool|int|float|string|null> $attributes */
    public function __construct(
        public string $serviceName = "strands-php",
        public array $attributes = [],
    ) {
        if ($this->serviceName === "") {
            throw new \InvalidArgumentException("serviceName cannot be empty.");
        }
    }

    public static function fromConfig(TelemetryConfig $config): self
    {
        return new self($config->serviceName, $config->attributes);
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function merge(
        array $attributes = [],
        ?string $serviceName = null,
    ): self {
        return new self(
            serviceName: $serviceName ?? $this->serviceName,
            attributes: array_merge($this->attributes, $attributes),
        );
    }

    /** @return array<string, bool|int|float|string|null> */
    public function otlpAttributes(): array
    {
        return array_merge(
            ["service.name" => $this->serviceName],
            $this->attributes,
        );
    }

    /** @return array{service_name: string, attributes: array<string, bool|int|float|string|null>} */
    public function toArray(): array
    {
        return [
            "service_name" => $this->serviceName,
            "attributes" => $this->attributes,
        ];
    }

    /** @return array{service_name: string, attributes: array<string, bool|int|float|string|null>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
