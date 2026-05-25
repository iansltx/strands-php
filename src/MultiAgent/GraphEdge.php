<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

final readonly class GraphEdge implements \JsonSerializable
{
    /** @var (\Closure(GraphNodeResult, list<GraphNodeResult>): bool)|null */
    private ?\Closure $condition;

    /**
     * @param (callable(GraphNodeResult, list<GraphNodeResult>): bool)|null $condition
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

        $this->condition =
            $condition === null ? null : \Closure::fromCallable($condition);
    }

    /** @param list<GraphNodeResult> $history */
    public function allows(GraphNodeResult $result, array $history): bool
    {
        if ($this->condition === null) {
            return true;
        }

        return ($this->condition)($result, $history);
    }

    /** @return array{from: string, to: string, conditional: bool} */
    public function jsonSerialize(): array
    {
        return [
            "from" => $this->from,
            "to" => $this->to,
            "conditional" => $this->condition !== null,
        ];
    }
}
