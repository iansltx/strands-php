<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class SpanRecord implements \JsonSerializable
{
    /**
     * @param array<string, bool|int|float|string|null> $attributes
     * @param list<ExceptionEvent> $exceptions
     */
    public function __construct(
        public string $name,
        public int $startedAt,
        public ?int $endedAt,
        public array $attributes = [],
        public array $exceptions = [],
    ) {
    }

    public function duration(): ?int
    {
        if ($this->endedAt === null) {
            return null;
        }

        return $this->endedAt - $this->startedAt;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'startedAt' => $this->startedAt,
            'endedAt' => $this->endedAt,
            'duration' => $this->duration(),
            'attributes' => $this->attributes,
            'exceptions' => array_map(
                static fn(ExceptionEvent $event): array => $event->toArray(),
                $this->exceptions,
            ),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
