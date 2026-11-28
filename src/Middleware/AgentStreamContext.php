<?php

declare(strict_types=1);

namespace Strands\Middleware;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\Message;
use Strands\Support\Uuid5;

/**
 * Context passed to AgentStreamStage middleware.
 *
 * Wraps the entire agent output stream at the outermost interception point, so middleware
 * can filter, transform, or inject events across a whole invocation pass, or gate the pass
 * behind a human-in-the-loop interrupt.
 *
 * ``messages`` is only the input for this pass, not history. The terminal appends it,
 * so replacements reach durable history and a short-circuit appends nothing.
 * ``invocationState`` is shared with the event loop. The upstream copy-vs-reference
 * contract is not finalized; PHP message values are immutable and arrays use copy-on-write.
 *
 * Supports middleware-initiated interrupts via {@see interrupt()} for human-in-the-loop
 * approval flows.
 */
final class AgentStreamContext
{
    /**
     * Mirrors upstream ``strands.interrupt._AGENT_STREAM_INTERRUPT_ID_PREFIX``.
     */
    private const string INTERRUPT_ID_PREFIX = 'v1:middleware_agent_stream:';

    /**
     * @param list<Message> $messages Input for this pass, appended only by the terminal.
     * @param array<string, Interrupt> $interrupts A SNAPSHOT of the agent's interrupts
     *   taken before the pass, threaded in so ``interrupt()`` can resolve prior responses.
     *   It is a snapshot rather than the live map because this context's lifetime spans the
     *   whole pass: a tool cycle within the same pass ends and clears the live interrupts,
     *   so reading a snapshot keeps a gate's re-read after ``$next`` stable.
     */
    public function __construct(
        public Agent $agent,
        public array $messages,
        public StateStore $invocationState,
        private readonly array $interrupts,
        public readonly ?InvocationContext $invocationContext = null,
    ) {
    }

    /**
     * Return a shallow copy while retaining the pass-start interrupt snapshot.
     *
     * @param list<Message>|ContextField $messages
     */
    public function replace(
        array|ContextField $messages = ContextField::Unchanged,
        StateStore|ContextField $invocationState = ContextField::Unchanged,
    ): self {
        return new self(
            agent: $this->agent,
            messages: $messages === ContextField::Unchanged ? $this->messages : $messages,
            invocationState: $invocationState === ContextField::Unchanged ? $this->invocationState : $invocationState,
            interrupts: $this->interrupts,
            invocationContext: $this->invocationContext,
        );
    }

    /** @param list<Message> $messages */
    public function withMessages(array $messages): self
    {
        return $this->replace(messages: $messages);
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
     * This method is read-only with respect to interrupt state (see
     * {@see ResolveMiddlewareInterrupt}): the run loop registers the interrupt in its
     * ``InterruptException`` handler as the single source of truth.
     *
     * @param string $name User-defined name for the interrupt. The name must be unique
     *   across all agent-stream middleware that share an interrupt map — including across
     *   agents in a Graph/Swarm. Two gates with the same name collide and share one
     *   response.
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
            $this->interrupts,
            $this->interruptId($name),
            $name,
            $reason,
            $response,
        );
    }

    /**
     * Derive the interrupt id for ``$name``, namespaced to the agent-stream stage.
     *
     * Follows the SDK's ``v1:`` interrupt-id scheme (see upstream ``types/interrupt.py``),
     * hashing the user-provided name so ids stay stable across resumes.
     */
    private function interruptId(string $name): string
    {
        return sprintf('%s%s', self::INTERRUPT_ID_PREFIX, Uuid5::of($name));
    }
}
