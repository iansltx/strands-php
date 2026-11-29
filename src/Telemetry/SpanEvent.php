<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class SpanEvent
{
    /** @param array<string, bool|int|float|string|null> $attributes */
    public function __construct(
        public string $name,
        public int $time,
        public array $attributes = [],
    ) {
    }

    /** @return array{name: string, time: int, attributes: array<string, bool|int|float|string|null>} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'time' => $this->time, 'attributes' => $this->attributes];
    }
}
