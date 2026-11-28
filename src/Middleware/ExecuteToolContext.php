<?php

declare(strict_types=1);

namespace Strands\Middleware;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\CancellationSignal;
use Strands\Agent\StateStore;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Interrupt\InterruptState;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Uuid5;
use Strands\Tools\Tool;

/**
 * Context passed to ExecuteToolStage middleware.
 *
 * ``toolUse`` is a shallow copy of the executor's tool-use block, so middleware cannot
 * corrupt executor state through it. Port note for PHP: ``ToolUseBlock`` itself is a readonly
 * value object, while its ``input`` array is passed by value (primitive arrays cannot be
 * mutated in place across contexts) but any nested objects inside it are shared by reference
 * — replacing ``toolUse`` with a new {@see ToolUseBlock} is the isolated path, mirroring
 * upstream's "build a new ToolUse and pass a modified context". ``invocationState`` is shared
 * by reference (matching how hooks receive it).
 *
 * ``cancelSignal`` is the executor's own signal, passed on to the tool independently of this
 * context: middleware can observe it, but replacing it does not change the signal the tool
 * receives.
 *
 * Supports middleware-initiated interrupts via {@see interrupt()} for human-in-the-loop
 * approval flows.
 */
final class ExecuteToolContext
{
    public function __construct(
        public Agent $agent,
        public ?Tool $tool,
        public ToolUseBlock $toolUse,
        public StateStore $invocationState,
        public ?CancellationSignal $cancelSignal,
        /**
         * Interrupt state is threaded in from the agent so ``interrupt()`` can resolve prior
         * responses. Upstream passes the agent's LIVE interrupts map for this stage (the
         * executor is the sole constructor and always supplies it); the lookup therefore goes
         * through {@see liveInterrupts()}, which re-reads the map at each ``interrupt()``
         * call instead of taking a snapshot.
         */
        private readonly InterruptState $interruptState,
        public readonly ?InvocationContext $invocationContext = null,
    ) {
    }

    /** Return a shallow copy; executor-owned agent, cancellation, and interrupt state stay unchanged. */
    public function replace(
        Tool|ContextField|null $tool = ContextField::Unchanged,
        ToolUseBlock|ContextField $toolUse = ContextField::Unchanged,
        StateStore|ContextField $invocationState = ContextField::Unchanged,
    ): self {
        return new self(
            agent: $this->agent,
            tool: $tool === ContextField::Unchanged ? $this->tool : $tool,
            toolUse: $toolUse === ContextField::Unchanged ? $this->toolUse : $toolUse,
            invocationState: $invocationState === ContextField::Unchanged ? $this->invocationState : $invocationState,
            cancelSignal: $this->cancelSignal,
            interruptState: $this->interruptState,
            invocationContext: $this->invocationContext,
        );
    }

    public function withTool(?Tool $tool): self
    {
        return $this->replace(tool: $tool);
    }

    public function withToolUse(ToolUseBlock $toolUse): self
    {
        return $this->replace(toolUse: $toolUse);
    }

    public function withInvocationState(StateStore $invocationState): self
    {
        return $this->replace(invocationState: $invocationState);
    }

    /**
     * Request a human-in-the-loop interrupt.
     *
     * On first execution (no prior response) this raises {@see InterruptException} to halt
     * the agent. After the user resumes with a response, the second call returns that
     * response. Providing ``response`` preemptively skips the interrupt entirely.
     *
     * This method is read-only with respect to interrupt state: it inspects prior responses
     * but does not register the interrupt itself. The tool executor registers it (in its
     * ``InterruptException`` handler) as the single source of truth, matching the TypeScript
     * SDK where middleware interrupts never write to interrupt state.
     *
     * @param string $name User-defined name for the interrupt. The interrupt id is scoped to
     *   the tool call (``v1:middleware_execute_tool:<toolUseId>:<uuid5(name)>``) but not to
     *   the individual middleware, so the name must be unique across all middleware that
     *   interrupt this tool call — two middleware using the same name on the same tool call
     *   collide and share one response. (This matches the hook/tool interrupt contract,
     *   which is likewise unique per tool call, not per callback.)
     * @param mixed $reason Optional reason for the interrupt (surfaced to the user).
     * @param mixed $response Optional preemptive response — when set, no interrupt is raised.
     *
     * @return MiddlewareInterruptResult The user's response wrapped in a result.
     *
     * @throws InterruptException When no response is available yet and none was provided.
     */
    public function interrupt(string $name, mixed $reason = null, mixed $response = null): MiddlewareInterruptResult
    {
        return ResolveMiddlewareInterrupt::resolve(
            $this->liveInterrupts(),
            $this->interruptId($name),
            $name,
            $reason,
            $response,
        );
    }

    /**
     * Re-read the agent's live interrupt map keyed by id, mirroring upstream passing the
     * agent's live ``interrupts`` dict for this stage.
     *
     * @return array<string, Interrupt>
     */
    private function liveInterrupts(): array
    {
        $interrupts = [];
        foreach ($this->interruptState->all() as $interrupt) {
            $interrupts[$interrupt->id] = $interrupt;
        }

        return $interrupts;
    }

    /**
     * Derive the interrupt id for ``$name``, namespaced by the tool call.
     *
     * Follows the SDK's ``v1:`` interrupt-id scheme (see upstream ``types/interrupt.py``),
     * hashing the user-provided name so ids stay stable across resumes for the same tool
     * call.
     */
    private function interruptId(string $name): string
    {
        return sprintf(
            'v1:middleware_execute_tool:%s:%s',
            $this->toolUse->toolUseId,
            Uuid5::of($name),
        );
    }
}
