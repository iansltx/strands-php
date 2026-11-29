<?php

declare(strict_types=1);

namespace Strands\Telemetry;

interface EventSpan extends Span
{
    /** @param array<string, bool|int|float|string|null> $attributes */
    public function addEvent(string $name, array $attributes = []): void;
}
