<?php

declare(strict_types=1);

namespace Strands\Middleware;

/**
 * A stage token identifying a middleware interception point.
 *
 * Handlers registered for the bare stage default to the Wrap phase — the PHP port of
 * upstream ``add_middleware(stage, handler)``, which appends a wrap handler when the stage
 * itself is passed. Register for a specific phase by passing one of the sub-tokens returned
 * by {@see input()}, {@see output()} or {@see wrap()}.
 */
final class MiddlewareStage
{
    public function __construct(public readonly string $name)
    {
    }

    /**
     * Phase sub-token for Input handlers — transforms context before execution.
     */
    public function input(): MiddlewareInputPhase
    {
        return new MiddlewareInputPhase($this, MiddlewarePhase::Input);
    }

    /**
     * Phase sub-token for Wrap handlers — full generator wrap.
     */
    public function wrap(): MiddlewareWrapPhase
    {
        return new MiddlewareWrapPhase($this, MiddlewarePhase::Wrap);
    }

    /**
     * Phase sub-token for Output handlers — transforms the stage result after execution.
     */
    public function output(): MiddlewareOutputPhase
    {
        return new MiddlewareOutputPhase($this, MiddlewarePhase::Output);
    }
}
