<?php

declare(strict_types=1);

namespace Strands\Middleware;

/**
 * Wrapper passed to and returned from Output phase handlers.
 *
 * Wrapping the value (rather than handing back the raw result) gives Output handlers a
 * stable surface to evolve — e.g. aggregated metadata fields could be added here later
 * without changing the handler signature.
 *
 * Attributes:
 *   value: The stage's result — the stage terminal's generator return value (e.g. the
 *          model stop reason for InvokeModelStage).
 */
final readonly class MiddlewareResult
{
    public function __construct(public mixed $value)
    {
    }

    /**
     * Return a copy with ``value`` replaced.
     *
     * Port of upstream's ``replace(value=...)`` convenience wrapper so Output handlers don't
     * need to reach for the constructor directly:
     *
     *     return $result->withValue($transformedEvent);
     */
    public function withValue(mixed $value): self
    {
        return new self($value);
    }
}
