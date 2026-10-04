<?php

declare(strict_types=1);

namespace Strands\Middleware;

/**
 * Phase sub-token for Input handlers — transforms context before execution.
 *
 * Input handlers are pure synchronous context transforms: they receive the context, return
 * the transformed context, and never see stage events or the stage result. The first
 * registered input handler is outermost and each one sees the previous transformation.
 */
final readonly class MiddlewareInputPhase
{
    public function __construct(
        public readonly MiddlewareStage $stage,
        public readonly MiddlewarePhase $phase,
    ) {
    }
}
