<?php

declare(strict_types=1);

namespace Strands\Telemetry;

/** @internal Carries the allocated trace context through recording and export. */
interface ContextAwareTracer extends Tracer
{
    /** @param array<string, bool|int|float|string|null> $attributes */
    public function startSpanWithContext(string $name, array $attributes, TelemetryContext $context): Span;
}
