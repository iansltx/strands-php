<?php

declare(strict_types=1);

namespace Strands\Telemetry;

interface Span
{
    public function name(): string;

    public function setAttribute(
        string $key,
        bool|int|float|string|null $value,
    ): void;

    public function recordException(\Throwable $exception): void;

    public function end(): void;

    public function isEnded(): bool;
}
