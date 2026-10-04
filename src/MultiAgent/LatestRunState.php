<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

/**
 * Mutable holder for an orchestrator's most recently committed run state.
 *
 * Graph and Swarm are immutable value objects whose execution state lives in generator
 * locals, so — like {@see RestoredMultiAgentState} — they need a mutable sidecar to expose
 * state to callers outside the run loop. This holder carries the latest committed
 * GraphRunResult/SwarmResult so {@see Graph::serializeState()} and
 * {@see Swarm::serializeState()} can capture live mid-run state (mirroring upstream's
 * in-memory GraphState/SwarmState, which session persistence serializes after each node).
 */
final class LatestRunState
{
    private ?MultiAgentRunResult $latest = null;

    /** @var array<string, mixed> */
    private array $invocationState = [];

    /**
     * Record the latest committed run result.
     *
     * The invocation state of the run that produced the result is retained when not
     * provided, so a final result recorded at invocation end keeps the invocation state
     * captured mid-run (used to evaluate conditional edges during serialization).
     *
     * @param array<string, mixed> $invocationState
     */
    public function record(
        MultiAgentRunResult $result,
        array $invocationState = [],
    ): void {
        $this->latest = $result;
        if ($invocationState !== []) {
            $this->invocationState = $invocationState;
        }
    }

    public function latest(): ?MultiAgentRunResult
    {
        return $this->latest;
    }

    /** @return array<string, mixed> */
    public function invocationState(): array
    {
        return $this->invocationState;
    }

    public function clear(): void
    {
        $this->latest = null;
        $this->invocationState = [];
    }
}
