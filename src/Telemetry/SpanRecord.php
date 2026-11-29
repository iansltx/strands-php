<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class SpanRecord implements \JsonSerializable
{
    /**
     * @param array<string, bool|int|float|string|null> $attributes
     * @param list<ExceptionEvent> $exceptions
     * @param list<SpanEvent> $events
     */
    public function __construct(
        public string $name,
        public int $startedAt,
        public ?int $endedAt,
        public array $attributes = [],
        public array $exceptions = [],
        public ?TelemetryContext $context = null,
        public array $events = [],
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
        $data = [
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
        if ($this->context !== null) {
            $data['traceId'] = $this->context->traceId;
            $data['spanId'] = $this->context->spanId;
            if ($this->context->parentSpanId !== null) {
                $data['parentSpanId'] = $this->context->parentSpanId;
            }
        }
        if ($this->events !== []) {
            $data['events'] = array_map(static fn (SpanEvent $event): array => $event->toArray(), $this->events);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
