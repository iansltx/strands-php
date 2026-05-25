<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class TelemetryConfig
{
    /** @param array<string, bool|int|float|string|null> $attributes */
    public function __construct(
        public bool $enabled = true,
        public string $serviceName = "strands-php",
        public array $attributes = [],
    ) {
        if ($this->serviceName === "") {
            throw new \InvalidArgumentException("serviceName cannot be empty.");
        }
    }

    public function resource(): TelemetryResource
    {
        return TelemetryResource::fromConfig($this);
    }
}
