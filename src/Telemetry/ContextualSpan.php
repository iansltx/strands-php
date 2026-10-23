<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class ContextualSpan implements Span
{
    public function __construct(
        private Span $delegate,
        public TelemetryContext $context,
        public ?TelemetryContext $parent,
    ) {
    }

    public function activate(): TelemetryScope
    {
        return CurrentContext::activate($this->context);
    }

    public function name(): string
    {
        return $this->delegate->name();
    }

    public function setAttribute(string $key, bool|int|float|string|null $value): void
    {
        $this->delegate->setAttribute($key, $value);
    }

    public function recordException(\Throwable $exception): void
    {
        $this->delegate->recordException($exception);
    }

    public function end(): void
    {
        $this->delegate->end();
    }

    public function isEnded(): bool
    {
        return $this->delegate->isEnded();
    }
}
