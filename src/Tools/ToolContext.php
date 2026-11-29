<?php

declare(strict_types=1);

namespace Strands\Tools;

use Strands\Agent\LocalAgent;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Agent\CancellationSignal;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Interrupt\InterruptState;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Uuid5;

final readonly class ToolContext
{
    public function __construct(
        public ToolUseBlock $toolUse,
        public LocalAgent $agent,
        public StateStore $invocationState,
        public ?CancellationSignal $cancellationSignal = null,
        public ?InterruptState $interruptState = null,
        public ?InvocationContext $invocationContext = null,
    ) {
    }

    /**
     * Trigger an interrupt with a reason.
     *
     * Raises InterruptException the first time the interrupt is raised, stopping the
     * agent loop; once the caller resumes with responses for the reported interrupt,
     * this returns the human response. Ported from the upstream _Interruptible
     * protocol: the interrupt is registered against the agent's interrupt state keyed
     * by `v1:tool_call:{toolUseId}:{uuid5(name)}`, using setdefault semantics — a
     * previously unanswered interrupt wins over a preemptive response, and a
     * preemptive response is registered (with its response) when the interrupt is
     * new.
     *
     * Args: name: User defined name for the interrupt. Must be unique across tool
     * callbacks; reason: user provided reason for the interrupt; response: preemptive
     * response from a user if available.
     */
    public function interrupt(string $name, mixed $reason = null, mixed $response = null): mixed
    {
        $interruptState = $this->interruptState;
        if (!$interruptState instanceof InterruptState) {
            throw new \LogicException('agent instance attribute not set: interrupt state is unavailable.');
        }

        $id = sprintf('v1:tool_call:%s:%s', $this->toolUse->toolUseId, Uuid5::of($name));

        $live = $interruptState->registerIfAbsent(
            new Interrupt(id: $id, name: $name, reason: $reason, response: $response),
        );
        if ($live->response !== null) {
            return $live->response;
        }

        throw new InterruptException($live);
    }
}
