<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final class InMemoryTracer implements Tracer
{
    /** @var list<SpanRecord> */
    private array $spans = [];

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param callable(): int|null $clock */
    public function __construct(?callable $clock = null)
    {
        $this->clock = \Closure::fromCallable(
            $clock ?? static fn(): int => (int) hrtime(true),
        );
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function startSpan(string $name, array $attributes = []): Span
    {
        if ($name === '') {
            throw new \InvalidArgumentException('Span name cannot be empty.');
        }

        $clock = $this->clock;

        return new InMemorySpan(
            spanName: $name,
            startedAt: $clock(),
            attributes: $attributes,
            clock: $clock,
            onEnd: function (SpanRecord $record): void {
                $this->spans[] = $record;
            },
        );
    }

    /** @return list<SpanRecord> */
    public function spans(): array
    {
        return $this->spans;
    }

    public function reset(): void
    {
        $this->spans = [];
    }
}
