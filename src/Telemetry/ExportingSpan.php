<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final class ExportingSpan implements EventSpan
{
    /** @var array<string, bool|int|float|string|null> */
    private array $attributes;

    /** @var list<ExceptionEvent> */
    private array $exceptions = [];

    /** @var list<SpanEvent> */
    private array $events = [];

    private ?int $endedAt = null;

    /** @var \Closure(): int */
    private \Closure $clock;

    /**
     * @param array<string, bool|int|float|string|null> $attributes
     * @param callable(): int $clock
     */
    public function __construct(
        private readonly ?Span $delegate,
        private readonly string $spanName,
        private readonly int $startedAt,
        array $attributes,
        callable $clock,
        private readonly TelemetryExporter $exporter,
        private readonly TelemetryResource $resource,
        private readonly ?TelemetryContext $context = null,
    ) {
        $this->attributes = $attributes;
        $this->clock = \Closure::fromCallable($clock);
    }

    public function name(): string
    {
        return $this->spanName;
    }

    public function setAttribute(
        string $key,
        bool|int|float|string|null $value,
    ): void {
        $this->assertOpen();
        $this->delegate?->setAttribute($key, $value);
        $this->attributes[$key] = $value;
    }

    public function recordException(\Throwable $exception): void
    {
        $this->assertOpen();
        $this->delegate?->recordException($exception);
        $this->exceptions[] = ExceptionEvent::fromThrowable($exception);
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function addEvent(string $name, array $attributes = []): void
    {
        $this->assertOpen();
        $this->events[] = new SpanEvent($name, ($this->clock)(), $attributes);
        if ($this->delegate instanceof EventSpan) {
            $this->delegate->addEvent($name, $attributes);
        }
    }

    public function end(): void
    {
        if ($this->endedAt !== null) {
            return;
        }

        $this->delegate?->end();
        $clock = $this->clock;
        $this->endedAt = $clock();
        $this->exporter->exportSpan(
            new SpanRecord(
                name: $this->spanName,
                startedAt: $this->startedAt,
                endedAt: $this->endedAt,
                attributes: $this->attributes,
                exceptions: $this->exceptions,
                context: $this->context,
                events: $this->events,
            ),
            $this->resource,
        );
    }

    public function isEnded(): bool
    {
        return $this->endedAt !== null;
    }

    private function assertOpen(): void
    {
        if ($this->endedAt !== null) {
            throw new \LogicException("Cannot mutate an ended span.");
        }
    }
}
