<?php

declare(strict_types=1);

namespace Strands\Middleware;

/**
 * Phase sub-token for Output handlers — transforms result after execution.
 *
 * Output handlers ``callable(MiddlewareResult $result): MiddlewareResult`` receive and
 * return a {@see MiddlewareResult} wrapping the stage result (the terminal's generator
 * return value). They never see the streamed events.
 */
final readonly class MiddlewareOutputPhase
{
    public function __construct(
        public readonly MiddlewareStage $stage,
        public readonly MiddlewarePhase $phase,
    ) {
    }
}
