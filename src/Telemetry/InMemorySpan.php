<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final class InMemorySpan implements Span
{
    /** @var array<string, bool|int|float|string|null> */
    private array $attributes;

    /** @var list<ExceptionEvent> */
    private array $exceptions = [];

    private ?int $endedAt = null;

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @var \Closure(SpanRecord): void */
    private \Closure $onEnd;

    /**
     * @param array<string, bool|int|float|string|null> $attributes
     * @param callable(): int $clock
     * @param callable(SpanRecord): void $onEnd
     */
    public function __construct(
        private readonly string $spanName,
        private readonly int $startedAt,
        array $attributes,
        callable $clock,
        callable $onEnd,
    ) {
        $this->attributes = $attributes;
        $this->clock = \Closure::fromCallable($clock);
        $this->onEnd = \Closure::fromCallable($onEnd);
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
        $this->attributes[$key] = $value;
    }

    public function recordException(\Throwable $exception): void
    {
        $this->assertOpen();
        $this->exceptions[] = ExceptionEvent::fromThrowable($exception);
    }

    public function end(): void
    {
        if ($this->endedAt !== null) {
            return;
        }

        $clock = $this->clock;
        $this->endedAt = $clock();

        $onEnd = $this->onEnd;
        $onEnd(
            new SpanRecord(
                name: $this->spanName,
                startedAt: $this->startedAt,
                endedAt: $this->endedAt,
                attributes: $this->attributes,
                exceptions: $this->exceptions,
            ),
        );
    }

    public function isEnded(): bool
    {
        return $this->endedAt !== null;
    }

    private function assertOpen(): void
    {
        if ($this->endedAt !== null) {
            throw new \LogicException('Cannot mutate an ended span.');
        }
    }
}
