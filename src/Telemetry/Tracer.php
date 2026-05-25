<?php

declare(strict_types=1);

namespace Strands\Telemetry;

interface Tracer
{
    /** @param array<string, bool|int|float|string|null> $attributes */
    public function startSpan(string $name, array $attributes = []): Span;
}
