<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final class ExportingTracer implements Tracer
{
    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param callable(): int|null $clock */
    public function __construct(
        private readonly Tracer $delegate,
        private readonly TelemetryExporter $exporter,
        private readonly TelemetryResource $resource,
        ?callable $clock = null,
    ) {
        $this->clock = \Closure::fromCallable(
            $clock ?? static fn(): int => (int) hrtime(true),
        );
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function startSpan(string $name, array $attributes = []): Span
    {
        $delegateSpan = $this->delegate->startSpan($name, $attributes);
        $clock = $this->clock;

        return new ExportingSpan(
            delegate: $delegateSpan,
            spanName: $name,
            startedAt: $clock(),
            attributes: $attributes,
            clock: $clock,
            exporter: $this->exporter,
            resource: $this->resource,
        );
    }
}
