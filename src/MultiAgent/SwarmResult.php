<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\AgentResult;
use Strands\Agent\InvocationContext;
use Strands\Models\Metrics;
use Strands\Models\Usage;

final readonly class SwarmResult implements MultiAgentRunResult, MultiAgentAccounting, \Stringable
{
    /** @var list<SwarmMemberResult> */
    public array $results;

    /** @var array<string, string> */
    public array $sharedContext;

    /** @var list<SwarmHandoff> */
    public array $handoffs;

    private SharedContext $shared;

    /**
     * @param list<SwarmMemberResult> $results
     * @param array<string, string> $sharedContext
     * @param list<SwarmHandoff> $handoffs
     */
    public function __construct(
        array $results,
        array $sharedContext = [],
        array $handoffs = [],
        public MultiAgentStatus $status = MultiAgentStatus::Completed,
        public ?string $reason = null,
        ?SharedContext $shared = null,
        public int $executionCount = 0,
        public int $executionTime = 0,
        private Usage $accumulatedUsage = new Usage(),
        private Metrics $accumulatedMetrics = new Metrics(0.0),
        public ?InvocationContext $invocationContext = null,
    ) {
        if ($results === []) {
            throw new \InvalidArgumentException(
                "Swarm result requires at least one member result.",
            );
        }

        $this->results = array_values($results);
        $this->sharedContext = $sharedContext;
        $this->handoffs = array_values($handoffs);
        $this->shared = $shared ?? new SharedContext();
    }

    public function accumulatedUsage(): Usage
    {
        return $this->accumulatedUsage;
    }

    public function accumulatedMetrics(): Metrics
    {
        return $this->accumulatedMetrics;
    }

    public function executionCount(): int
    {
        return $this->executionCount;
    }

    public function executionTime(): int
    {
        return $this->executionTime;
    }

    public function status(): MultiAgentStatus
    {
        return $this->status;
    }

    /** @internal */
    public function withFailure(string $reason): self
    {
        return clone($this, ['status' => MultiAgentStatus::Failed, 'reason' => $reason]);
    }

    public function last(): SwarmMemberResult
    {
        return $this->results[count($this->results) - 1];
    }

    /** @return list<SwarmMemberResult> */
    public function nodeResults(): array
    {
        return $this->results;
    }

    /** @return array<string, string> */
    public function texts(): array
    {
        $texts = [];
        foreach ($this->results as $result) {
            $texts[$result->memberId] = $result->text();
        }

        return $texts;
    }

    public function text(?string $separator = null): string
    {
        if ($separator === null) {
            return $this->last()->text();
        }

        return implode(
            $separator,
            array_map(
                static fn(SwarmMemberResult $result): string => $result->text(),
                $this->results,
            ),
        );
    }

    /**
     * Human-readable string form, mirroring upstream `MultiAgentResult.__str__`.
     *
     * Priority order:
     * 1. Interrupts (if present) render as the stringified interrupt payloads.
     * 2. Node results render as `<memberId>: <member text>`, one per line, skipping members whose
     *    text is empty.
     *
     * Upstream strips exactly one framework separator newline that `AgentResult.__str__` appends.
     * PHP appends no such separator, so nothing is stripped and every user-owned whitespace
     * character in the payload survives.
     */
    public function __toString(): string
    {
        $interrupts = $this->interrupts();
        if ($interrupts !== []) {
            return self::stringifyInterrupts($interrupts);
        }

        $parts = [];
        foreach ($this->results as $memberResult) {
            $text = $memberResult->__toString();
            if ($text !== "") {
                $parts[] = $memberResult->memberId . ": " . $text;
            }
        }

        return implode("\n", $parts);
    }

    /** @param list<mixed> $interrupts */
    private static function stringifyInterrupts(array $interrupts): string
    {
        $payloads = [];
        foreach ($interrupts as $interrupt) {
            $payloads[] = $interrupt instanceof \JsonSerializable
                ? $interrupt->jsonSerialize()
                : $interrupt;
        }

        $encoded = json_encode(
            $payloads,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return $encoded === false ? "" : $encoded;
    }

    public function resultFor(string $memberId): ?SwarmMemberResult
    {
        for ($index = count($this->results) - 1; $index >= 0; $index--) {
            $result = $this->results[$index];
            if ($result->memberId === $memberId) {
                return $result;
            }
        }

        return null;
    }

    public function finalMemberId(): string
    {
        return $this->last()->memberId;
    }

    /** @return list<string> */
    public function path(): array
    {
        return array_map(
            static fn(SwarmMemberResult $result): string => $result->memberId,
            $this->results,
        );
    }

    /** @return list<AgentResult> */
    public function agentResults(): array
    {
        $results = [];
        foreach ($this->results as $result) {
            array_push($results, ...$result->agentResults());
        }

        return $results;
    }

    /** @return list<mixed> */
    public function interrupts(): array
    {
        if ($this->status === MultiAgentStatus::Failed) {
            return [];
        }

        $interrupts = [];
        foreach ($this->results as $result) {
            array_push(
                $interrupts,
                ...ExecutionSupport::resultInterrupts($result->result),
            );
        }

        return $interrupts;
    }

    public function shared(): SharedContext
    {
        return $this->shared;
    }

    public function failureReason(): ?string
    {
        return $this->reason;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            "status" => $this->status->value,
            "finalMemberId" => $this->finalMemberId(),
            "results" => $this->results,
            "sharedContext" => $this->sharedContext,
            "shared" => $this->shared,
            "handoffs" => $this->handoffs,
            "reason" => $this->reason,
            "accumulatedUsage" => $this->accumulatedUsage->toArray(),
            "accumulatedMetrics" => $this->accumulatedMetrics->toArray(),
            "executionCount" => $this->executionCount,
            "executionTime" => $this->executionTime,
        ];
    }
}
