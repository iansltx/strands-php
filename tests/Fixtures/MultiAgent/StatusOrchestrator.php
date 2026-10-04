<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\MultiAgent;

use Generator;
use Strands\Agent\InvokeOptions;
use Strands\Messages\ContentBlock;
use Strands\Models\Metrics;
use Strands\Models\Usage;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\GraphNodeResult;
use Strands\MultiAgent\GraphRunResult;
use Strands\MultiAgent\MultiAgentOrchestrator;
use Strands\MultiAgent\MultiAgentRunResult;
use Strands\MultiAgent\MultiAgentStatus;

/**
 * Nested orchestrator that reports a caller-chosen status.
 *
 * Models a nested multi-agent node that reports FAILED *without* raising, which
 * upstream routes into `failed_nodes` instead of aborting the whole graph.
 */
final class StatusOrchestrator implements MultiAgentOrchestrator
{
    /** @var list<string|ContentBlock|array<mixed>> */
    public array $inputs = [];

    public int $calls = 0;

    public function __construct(
        private readonly string $orchestratorId,
        private readonly string $output,
        private readonly MultiAgentStatus $status,
        private readonly Usage $usage = new Usage(),
        private readonly int $executionCount = 1,
    ) {
    }

    public function id(): string
    {
        return $this->orchestratorId;
    }

    public function name(): string
    {
        return $this->orchestratorId;
    }

    public function description(): ?string
    {
        return null;
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function run(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): MultiAgentRunResult {
        return $this->result($input);
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, MultiAgentRunResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        yield from [];

        return $this->result($input);
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    private function result(
        string|ContentBlock|array $input,
    ): MultiAgentRunResult {
        $this->calls++;
        $this->inputs[] = $input;

        $step = new GraphNodeResult(
            nodeId: $this->orchestratorId,
            agent: $this,
            result: ExecutionSupport::syntheticAgentResult(
                $this->output,
                $this->status,
            ),
            status: $this->status,
            accumulatedUsage: $this->usage,
            executionCount: $this->executionCount,
        );

        return new GraphRunResult(
            steps: [$step],
            status: $this->status,
            totalNodes: 1,
            executionCount: $this->executionCount,
            executionTime: 1,
            accumulatedUsage: $this->usage,
            accumulatedMetrics: new Metrics(20.0),
        );
    }
}
