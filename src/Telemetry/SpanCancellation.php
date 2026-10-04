<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Agent\CancellationSignal;

final class SpanCancellation
{
    /**
     * End a span that was cancelled without marking it as success or failure.
     *
     * Mirrors upstream strands-py Tracer::end_span_with_cancellation: the span keeps its
     * default (unset) status instead of being recorded as an error, the cancellation type is
     * recorded as an attribute so trace consumers can distinguish cancellation from
     * incomplete instrumentation, and the span always ends - even when attribute writes fail.
     *
     * @param string $cancellationType Name of the cancellation mechanism, mirroring the
     *                                 upstream `type(cancellation).__name__` value.
     */
    public static function endWithCancellation(Span $span, string $cancellationType): void
    {
        if ($span->isEnded()) {
            return;
        }

        try {
            $span->setAttribute('gen_ai.event.end_time', self::utcTimestamp());
            $span->setAttribute('strands.cancellation.type', $cancellationType);
        } catch (\Throwable) {
            // Span bookkeeping must never abort cancellation handling.
        }

        $span->end();
    }

    /**
     * Cancellation type for a signal, mirroring the upstream class-name value.
     */
    public static function typeFor(?CancellationSignal $signal): ?string
    {
        if ($signal === null) {
            return null;
        }

        return (new \ReflectionClass($signal))->getShortName();
    }

    private static function utcTimestamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
    }
}
