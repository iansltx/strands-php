<?php

declare(strict_types=1);

namespace Strands\Tools;

use Generator;
use Strands\Agent\Agent;
use Strands\Agent\AgentResult;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Snapshot;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\ContentBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\Graph;
use Strands\MultiAgent\MultiAgentSnapshot;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\Swarm;

/** @internal */
final readonly class ChildAgentToolRunner
{
    private string $scope;

    public function __construct(private ToolContext $context, string $namespace)
    {
        $this->scope = $namespace . ':' . rawurlencode($context->toolUse->toolUseId) . ':';
    }

    public function isResuming(): bool
    {
        return $this->scopedInterrupts() !== [];
    }

    /** @return list<Interrupt> */
    private function scopedInterrupts(): array
    {
        $state = $this->context->interruptState;

        return $state?->isActivated() === true ? array_values(array_filter(
            $state->all(),
            fn (Interrupt $interrupt): bool => str_starts_with($interrupt->id, $this->scope),
        )) : [];
    }

    /**
     * @param string|list<ContentBlock> $input
     * @param callable(AgentResult): list<ContentBlock> $render
     * @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock>
     */
    public function run(
        Agent $child,
        string|array $input,
        callable $render,
        bool $persistInterruptedTurn = true,
        bool $propagateInvocationState = true,
    ): Generator {
        $state = $this->context->interruptState;
        $toolUse = $this->context->toolUse;
        $label = sprintf("Agent '%s'", $toolUse->name);
        $parentInterrupts = $this->scopedInterrupts();

        if ($parentInterrupts !== []) {
            $saved = $state?->childTurn($this->scope);
            if ($saved !== null) {
                $child->loadSnapshot(Snapshot::fromDict($saved));
            }
            $childIds = array_column($child->interrupts(), 'id');
            $responses = [];
            $matches = false;
            foreach ($parentInterrupts as $interrupt) {
                $childId = substr($interrupt->id, strlen($this->scope));
                if (in_array($childId, $childIds, true)) {
                    $matches = true;
                    if ($interrupt->response !== null) {
                        $responses[$childId] = $interrupt->response;
                    }
                }
            }
            if (!$matches || !$child->isInterrupted()) {
                return $this->failed("$label's interrupted turn is unavailable. The human response was not applied.");
            }

            $stream = $child->streamResume($responses, $this->context->cancellationSignal, $this->context->invocationContext);
        } else {
            $stream = $child->stream($input, new InvokeOptions(
                invocationState: $this->context->invocationState->all(),
                cancellationSignal: $this->context->cancellationSignal,
                invocationContext: $this->context->invocationContext,
            ));
        }

        try {
            foreach ($stream as $event) {
                yield new ToolStreamEvent(['toolUse' => $toolUse->toArray()['toolUse'], 'event' => $event]);
            }
        } finally {
            $child->memoryManager()?->flush();
        }

        $result = $stream->getReturn();
        if ($propagateInvocationState) {
            $this->context->invocationState->replace($result->invocationState);
        }
        if ($result->stopReason === StopReason::Interrupt && $result->interrupts !== []) {
            $this->suspend($result->interrupts, $state !== null && $persistInterruptedTurn ? $child->takeSnapshot() : null);
        }

        $state?->setChildTurn($this->scope, null);
        $error = match ($result->stopReason) {
            StopReason::Cancelled => $result->cancelSignalSet ? "$label cancelled" : null,
            StopReason::LimitTurns, StopReason::LimitOutputTokens,
            StopReason::LimitTotalTokens, StopReason::LimitStructuredOutputAttempts =>
                "$label stopped early ({$result->stopReason->value}): a limit on this call was reached, so its answer is incomplete",
            StopReason::ContentFiltered, StopReason::Refusal =>
                "$label stopped before finishing (stop_reason={$result->stopReason->value})." .
                ($result->text() === '' ? '' : "\n\nPartial output:\n" . rtrim($result->text(), "\n")),
            default => null,
        };

        return $error === null
            ? new ToolResultBlock($toolUse->toolUseId, 'success', $render($result))
            : $this->failed($error);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function runTeam(Graph|Swarm $team, string $task): Generator
    {
        $state = $this->context->interruptState;
        $parentInterrupts = $this->scopedInterrupts();
        $input = $task;
        if ($parentInterrupts !== []) {
            $saved = $state?->childTurn($this->scope);
            if ($saved === null) {
                return $this->failed($team->name() . ' could not restore its interrupted turn.');
            }
            MultiAgentSnapshot::loadSnapshot($team, Snapshot::fromDict($saved));
            $pending = ExecutionSupport::interruptMap($team->serializeState()['interrupts'] ?? null);
            if ($pending === []) {
                return $this->failed($team->name() . ' has no pending turn to resume.');
            }
            $responses = [];
            foreach ($parentInterrupts as $interrupt) {
                $id = substr($interrupt->id, strlen($this->scope));
                if (isset($pending[$id]) && $interrupt->response !== null) {
                    $responses[$id] = $interrupt->response;
                }
            }
            if ($responses === []) {
                $this->suspend(array_values($pending), null);
            }
            $input = ExecutionSupport::interruptInput($responses);
        }

        $stream = $team->stream($input, new InvokeOptions(
            invocationState: array_diff_key($this->context->invocationState->all(), ['request_state' => true]),
            invocationContext: $this->context->invocationContext,
        ));
        $toolUse = $this->context->toolUse;
        foreach ($stream as $event) {
            yield new ToolStreamEvent(['toolUse' => $toolUse->toArray()['toolUse'], 'event' => $event]);
        }
        $result = $stream->getReturn();
        $interrupts = array_values(ExecutionSupport::interruptMap($result->interrupts()));
        if ($result->status() === MultiAgentStatus::Interrupted && $interrupts !== []) {
            $this->suspend($interrupts, $state === null ? null : MultiAgentSnapshot::takeSnapshot($team));
        }
        $state?->setChildTurn($this->scope, null);

        $outputs = [];
        foreach ($result->nodeResults() as $node) {
            if ($node->text() !== '') {
                $outputs[$node->nodeId()] = $node->nodeId() . ': ' . $node->text();
            }
        }
        $text = implode("\n", $outputs);
        if ($result->status() !== MultiAgentStatus::Completed) {
            $reason = $result->failureReason() ?? 'status=' . $result->status()->value;
            return $this->failed(sprintf("%s stopped before completing (%s).\nPartial output:\n%s", $team->name(), $reason, $text));
        }

        return new ToolResultBlock($toolUse->toolUseId, 'success', [new TextBlock($text)]);
    }

    /** @param non-empty-list<Interrupt> $interrupts */
    private function suspend(array $interrupts, ?Snapshot $snapshot): never
    {
        $state = $this->context->interruptState;
        if ($state !== null) {
            if ($snapshot !== null) {
                $state->setChildTurn($this->scope, $snapshot->toDict());
            }
            $interrupts = array_map(fn (Interrupt $interrupt): Interrupt => new Interrupt(
                $this->scope . $interrupt->id,
                $interrupt->name,
                $interrupt->reason,
            ), $interrupts);
        }

        throw new InterruptException($interrupts[0], array_slice($interrupts, 1));
    }

    public function failed(string $message): ToolResultBlock
    {
        return new ToolResultBlock($this->context->toolUse->toolUseId, 'error', [new TextBlock($message)]);
    }
}
