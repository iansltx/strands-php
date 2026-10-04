<?php

declare(strict_types=1);

namespace Strands\Middleware;

/**
 * PHP stand-in for upstream's module-level stage singletons (``strands.middleware.stages``).
 *
 * Each factory memoizes its {@see MiddlewareStage} instance, so repeated calls return the
 * same object (matching Python) and handler registration keyed by stage token behaves as a
 * module-level singleton would.
 */
final class MiddlewareStages
{
    private static ?MiddlewareStage $invokeModel = null;

    private static ?MiddlewareStage $executeTool = null;

    private static ?MiddlewareStage $agentStream = null;

    /**
     * Built-in stage wrapping core model invocation.
     *
     * Middleware registered for this stage can rate-limit, cache, or transform model
     * inputs/outputs. The stage result is the value returned by the invocation terminal.
     */
    public static function invokeModel(): MiddlewareStage
    {
        return self::$invokeModel ??= new MiddlewareStage('invokeModel');
    }

    /**
     * Built-in stage wrapping individual tool execution.
     *
     * Middleware registered for this stage can add telemetry, validate inputs, mock
     * responses, or gate execution behind a human-in-the-loop interrupt. The stage result is
     * the value returned by the tool-chain terminal (the ToolResultBlock analogue, matching
     * upstream's "result event" convention).
     */
    public static function executeTool(): MiddlewareStage
    {
        return self::$executeTool ??= new MiddlewareStage('executeTool');
    }

    /**
     * Built-in stage wrapping the entire agent output stream (outermost interception point).
     *
     * Middleware registered for this stage can filter, transform, or inject events,
     * short-circuit the whole pass, or gate it behind a human-in-the-loop interrupt. The
     * stage result is the value returned by the pass terminal.
     *
     * Note: AgentStreamStage is internal — it is not part of the public middleware surface
     * in the TypeScript SDK (kept out of its public barrel); this port keeps the same note.
     */
    public static function agentStream(): MiddlewareStage
    {
        return self::$agentStream ??= new MiddlewareStage('agentStream');
    }
}
