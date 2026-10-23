<?php

declare(strict_types=1);

namespace Strands\Telemetry;

/** Applies the same constructor-attribute precedence and baggage policy to every span. */
final readonly class ContextualTracer implements Tracer
{
    public function __construct(public Tracer $delegate, private TelemetryConfig $config)
    {
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function startSpan(string $name, array $attributes = []): ContextualSpan
    {
        $parent = CurrentContext::current();
        $context = $parent === null ? TelemetryContext::create() : TelemetryContext::create(
            traceId: $parent->traceId,
            traceFlags: $parent->traceFlags,
            baggage: $parent->baggage,
        );
        $attributes = array_replace(['service.name' => $this->config->serviceName], $attributes, $this->config->attributes);
        foreach ($context->baggage as $key => $value) {
            if ($this->config->stampBaggageKey($key)) {
                $attributes[$key] = $value;
            }
        }
        $span = CurrentContext::run($context, fn(): Span => $this->delegate->startSpan($name, $attributes));

        return new ContextualSpan($span, $context, $parent);
    }
}
