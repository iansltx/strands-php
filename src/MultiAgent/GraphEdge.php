<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

final readonly class GraphEdge implements \JsonSerializable
{
    /**
     * Edge condition, invoked with the context-aware calling convention.
     *
     * Legacy two-argument conditions are stored as-is: PHP ignores surplus
     * positional arguments for userland callables, so they keep receiving the
     * source result and history only. This mirrors upstream's dispatch, where
     * legacy conditions are called with `GraphState` alone.
     *
     * @var (\Closure(GraphNodeResult, list<GraphNodeResult>, array<string, mixed>): bool)|null
     */
    private ?\Closure $condition;

    private bool $acceptsInvocationState;

    /**
     * @param (callable(GraphNodeResult, list<GraphNodeResult>): bool)|(callable(GraphNodeResult, list<GraphNodeResult>, array<string, mixed>): bool)|null $condition
     */
    public function __construct(
        public string $from,
        public string $to,
        ?callable $condition = null,
    ) {
        if ($from === "" || $to === "") {
            throw new \InvalidArgumentException(
                "Graph edge endpoints must be non-empty strings.",
            );
        }

        if ($condition === null) {
            $this->condition = null;
            $this->acceptsInvocationState = false;

            return;
        }

        $closure = \Closure::fromCallable($condition);
        $this->acceptsInvocationState = self::detectsInvocationState(
            $closure,
        );

        /** @var (\Closure(GraphNodeResult, list<GraphNodeResult>, array<string, mixed>): bool) $closure */
        $this->condition = $closure;
    }

    /**
     * Evaluate the edge condition.
     *
     * Conditions that opt into the invocation-state convention receive the runtime
     * context of the current graph invocation; legacy two-argument conditions are
     * called with the source result and history only.
     *
     * @param list<GraphNodeResult> $history
     * @param array<string, mixed> $invocationState
     */
    public function allows(
        GraphNodeResult $result,
        array $history,
        array $invocationState = [],
    ): bool {
        if ($this->condition === null) {
            return true;
        }

        return ($this->condition)($result, $history, $invocationState);
    }

    public function isConditional(): bool
    {
        return $this->condition !== null;
    }

    /**
     * Whether this edge's condition opted into the invocation-state convention.
     */
    public function acceptsInvocationState(): bool
    {
        return $this->acceptsInvocationState;
    }

    /** @return array{from: string, to: string, conditional: bool} */
    public function jsonSerialize(): array
    {
        return [
            "from" => $this->from,
            "to" => $this->to,
            "conditional" => $this->isConditional(),
        ];
    }

    /**
     * Detect conditions that opt into the invocation-state calling convention.
     *
     * Mirrors upstream signature inspection: a condition declaring a third
     * parameter (or a variadic signature) receives the invocation state, while
     * legacy two-argument conditions are called with state alone.
     */
    private static function detectsInvocationState(\Closure $condition): bool
    {
        $reflection = new \ReflectionFunction($condition);
        if ($reflection->isVariadic()) {
            return true;
        }

        return $reflection->getNumberOfParameters() >= 3;
    }
}
