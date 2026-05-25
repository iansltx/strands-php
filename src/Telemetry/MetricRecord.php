<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class MetricRecord implements \JsonSerializable
{
    /** @param array<string, bool|int|float|string|null> $attributes */
    public function __construct(
        public MetricKind $kind,
        public string $name,
        public int|float $value,
        public array $attributes = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'name' => $this->name,
            'value' => $this->value,
            'attributes' => $this->attributes,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
