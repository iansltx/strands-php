<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final class ExportingTracer implements ContextAwareTracer
{
    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param callable(): int|null $clock */
    public function __construct(
        private readonly ?Tracer $delegate,
        private readonly TelemetryExporter $exporter,
        private readonly TelemetryResource $resource,
        ?callable $clock = null,
    ) {
        $this->clock = \Closure::fromCallable(
            $clock ?? static fn (): int => (int) (microtime(true) * 1e9),
        );
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function startSpan(string $name, array $attributes = []): Span
    {
        return $this->startSpanWithContext($name, $attributes, TelemetryContext::childOf(CurrentContext::current()));
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function startSpanWithContext(string $name, array $attributes, TelemetryContext $context): Span
    {
        $delegateSpan = $this->delegate instanceof ContextAwareTracer
            ? $this->delegate->startSpanWithContext($name, $attributes, $context)
            : $this->delegate?->startSpan($name, $attributes);
        $clock = $this->clock;

        return new ExportingSpan(
            delegate: $delegateSpan,
            spanName: $name,
            startedAt: $clock(),
            attributes: $attributes,
            clock: $clock,
            exporter: $this->exporter,
            resource: $this->resource,
            context: $context,
        );
    }
}
