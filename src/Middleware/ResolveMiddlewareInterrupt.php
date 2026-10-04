<?php

declare(strict_types=1);

namespace Strands\Middleware;

use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;

/**
 * Port of strands-python's ``_resolve_middleware_interrupt``.
 *
 * Resolve a middleware-initiated interrupt without mutating interrupt state.
 *
 * Shared by every middleware context with an ``interrupt()`` (tool and agent-stream stages).
 * It inspects prior responses but never registers the interrupt: the stage's executor
 * registers it in its ``InterruptException`` handler as the single source of truth, matching
 * the TypeScript SDK where middleware interrupts never write to interrupt state.
 */
final class ResolveMiddlewareInterrupt
{
    /**
     * Resolve a middleware-initiated interrupt.
     *
     * @param array<string, Interrupt> $interrupts The prior-response lookup — the agent's
     *   interrupts keyed by id. For the tool stage this is the live map (re-read from
     *   interrupt state at each ``interrupt()`` call); for the agent-stream stage a snapshot
     *   taken before the pass (whose reads must survive a tool cycle ending mid-pass and
     *   clearing the live map).
     * @param string $interruptId The deterministic id for this interrupt.
     * @param string $name User-defined name for the interrupt.
     * @param mixed $reason Optional reason surfaced to the user.
     * @param mixed $response Optional preemptive response — fallback if no prior human
     *   response exists.
     *
     * @return MiddlewareInterruptResult The user's response wrapped in a result.
     *
     * @throws InterruptException When no response is available yet and none was provided.
     */
    public static function resolve(
        array $interrupts,
        string $interruptId,
        string $name,
        mixed $reason,
        mixed $response,
    ): MiddlewareInterruptResult {
        $existing = $interrupts[$interruptId] ?? null;
        if ($existing !== null && $existing->response !== null) {
            return new MiddlewareInterruptResult($existing->response);
        }

        if ($response !== null) {
            return new MiddlewareInterruptResult($response);
        }

        throw new InterruptException(new Interrupt(id: $interruptId, name: $name, reason: $reason));
    }
}
