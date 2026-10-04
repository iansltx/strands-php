<?php

declare(strict_types=1);

namespace Strands\Middleware;

/**
 * Phase sub-token for Wrap handlers — full generator wrap.
 *
 * Wrap handlers ``callable(mixed $context, callable $next): Generator`` receive the phase's
 * context stream and a ``$next`` callable that invokes the remaining chain, so they can
 * short-circuit, filter, transform, or inject stage events, and transform the chain's
 * return value. Within a phase, the last registered wrap handler wraps the terminal.
 */
final readonly class MiddlewareWrapPhase
{
    public function __construct(
        public readonly MiddlewareStage $stage,
        public readonly MiddlewarePhase $phase,
    ) {
    }
}
