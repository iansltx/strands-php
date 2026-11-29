<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\Agent;
use Strands\Session\SnapshotSessionManager;

final class GraphBuilder
{
    /** @var array<string, Agent|MultiAgentOrchestrator> */
    private array $nodes = [];

    /** @var list<GraphEdge> */
    private array $edges = [];

    private ?string $startNodeId = null;

    /** @var list<string> */
    private array $entryNodeIds = [];

    private int $maxSteps = 50;

    private string $id = "graph";

    private string $name = "Graph";

    private ?string $description = null;

    private ?float $nodeTimeout = null;

    private ?float $overallTimeout = null;

    private bool $resetOnRevisit = false;

    private ?SharedContext $sharedContext = null;

    private ?SnapshotSessionManager $sessionManager = null;

    /** @var array<string, bool|int|float|string|null> */
    private array $traceAttributes = [];

    public static function create(): self
    {
        return new self();
    }

    public function addNode(
        string $id,
        Agent|MultiAgentOrchestrator $agent,
    ): self {
        if ($id === "") {
            throw new \InvalidArgumentException(
                "Graph node id must be a non-empty string.",
            );
        }

        if (isset($this->nodes[$id])) {
            throw new \InvalidArgumentException(
                sprintf('Graph node "%s" is already registered.', $id),
            );
        }

        $this->nodes[$id] = $agent;
        $this->startNodeId ??= $id;

        return $this;
    }

    public function startAt(string $id): self
    {
        if ($id === "") {
            throw new \InvalidArgumentException(
                "Graph start node id must be a non-empty string.",
            );
        }

        $this->startNodeId = $id;

        return $this;
    }

    /**
     * Mark a node as an entry point alongside the start node.
     *
     * Mirrors upstream `set_entry_point`, which accepts several nodes and runs them
     * as concurrent roots of the first execution batch.
     */
    public function entryPoint(string $id): self
    {
        if ($id === "") {
            throw new \InvalidArgumentException(
                "Graph entry point id must be a non-empty string.",
            );
        }

        if (!in_array($id, $this->entryNodeIds, true)) {
            $this->entryNodeIds[] = $id;
        }

        return $this;
    }

    /** @param list<string> $ids */
    public function entryPoints(array $ids): self
    {
        foreach ($ids as $id) {
            $this->entryPoint($id);
        }

        return $this;
    }

    public function setEntryPoint(string $id): self
    {
        return $this->entryPoint($id);
    }

    /**
     * @param (callable(GraphNodeResult, list<GraphNodeResult>): bool)|(callable(GraphNodeResult, list<GraphNodeResult>, array<string, mixed>): bool)|null $condition
     */
    public function addEdge(
        string $from,
        string $to,
        ?callable $condition = null,
    ): self {
        $this->edges[] = new GraphEdge($from, $to, $condition);

        return $this;
    }

    public function maxSteps(int $maxSteps): self
    {
        if ($maxSteps < 1) {
            throw new \InvalidArgumentException(
                "Graph max steps must be greater than zero.",
            );
        }

        $this->maxSteps = $maxSteps;

        return $this;
    }

    public function nodeTimeout(float $seconds): self
    {
        $this->assertTimeout($seconds, "Graph node timeout");
        $this->nodeTimeout = $seconds;

        return $this;
    }

    public function overallTimeout(float $seconds): self
    {
        $this->assertTimeout($seconds, "Graph overall timeout");
        $this->overallTimeout = $seconds;

        return $this;
    }

    public function executionTimeout(float $seconds): self
    {
        return $this->overallTimeout($seconds);
    }

    public function resetOnRevisit(bool $enabled = true): self
    {
        $this->resetOnRevisit = $enabled;

        return $this;
    }

    public function sharedContext(SharedContext $sharedContext): self
    {
        $this->sharedContext = $sharedContext;

        return $this;
    }

    /**
     * Attach a snapshot session manager to the built graph.
     *
     * Mirrors upstream `set_session_manager`: the orchestrator (not its member agents)
     * owns session persistence.
     */
    public function sessionManager(
        ?SnapshotSessionManager $sessionManager,
    ): self {
        $this->sessionManager = $sessionManager;

        return $this;
    }

    /**
     * Attach a snapshot session manager to the built graph.
     *
     * Upstream alias for `set_session_manager`.
     */
    public function setSessionManager(
        ?SnapshotSessionManager $sessionManager,
    ): self {
        return $this->sessionManager($sessionManager);
    }

    public function setNodeTimeout(float $seconds): self
    {
        return $this->nodeTimeout($seconds);
    }

    public function setExecutionTimeout(float $seconds): self
    {
        return $this->executionTimeout($seconds);
    }

    public function maxNodeExecutions(int $maxExecutions): self
    {
        return $this->maxSteps($maxExecutions);
    }

    public function setMaxNodeExecutions(int $maxExecutions): self
    {
        return $this->maxNodeExecutions($maxExecutions);
    }

    public function id(string $id): self
    {
        if ($id === "") {
            throw new \InvalidArgumentException(
                "Graph id must be a non-empty string.",
            );
        }

        $this->id = $id;

        return $this;
    }

    public function name(string $name): self
    {
        if ($name === "") {
            throw new \InvalidArgumentException(
                "Graph name must be a non-empty string.",
            );
        }

        $this->name = $name;

        return $this;
    }

    public function description(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    public function traceAttributes(array $attributes): self
    {
        $this->traceAttributes = $attributes;

        return $this;
    }

    public function build(): Graph
    {
        if ($this->nodes === []) {
            throw new \InvalidArgumentException(
                "Graph requires at least one node.",
            );
        }

        $startNodeId = $this->startNodeId;
        if ($startNodeId === null) {
            throw new \LogicException(
                "Graph start node id could not be determined.",
            );
        }

        return new Graph(
            nodes: $this->nodes,
            edges: $this->edges,
            startNodeId: $startNodeId,
            maxSteps: $this->maxSteps,
            graphId: $this->id,
            graphName: $this->name,
            graphDescription: $this->description,
            nodeTimeout: $this->nodeTimeout,
            overallTimeout: $this->overallTimeout,
            resetOnRevisit: $this->resetOnRevisit,
            sharedContext: $this->sharedContext,
            entryNodeIds: $this->entryNodeIds,
            sessionManager: $this->sessionManager,
            traceAttributes: $this->traceAttributes,
        );
    }

    private function assertTimeout(float $seconds, string $label): void
    {
        if ($seconds <= 0.0) {
            throw new \InvalidArgumentException(
                sprintf("%s must be greater than zero.", $label),
            );
        }
    }
}
