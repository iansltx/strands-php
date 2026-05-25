<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\MultiAgent;

use Generator;
use Strands\Agent\InvokeOptions;
use Strands\Messages\ContentBlock;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\GraphNodeResult;
use Strands\MultiAgent\GraphRunResult;
use Strands\MultiAgent\MultiAgentOrchestrator;
use Strands\MultiAgent\MultiAgentRunResult;
use Strands\MultiAgent\MultiAgentStatus;

final class PersistentFakeOrchestrator implements MultiAgentOrchestrator
{
    private int $calls = 0;

    public function __construct(
        private readonly string $orchestratorId,
        private readonly string $output,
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

    public function calls(): int
    {
        return $this->calls;
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function run(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): MultiAgentRunResult {
        $this->calls++;
        $step = new GraphNodeResult(
            nodeId: $this->orchestratorId,
            agent: $this,
            result: ExecutionSupport::syntheticAgentResult($this->output),
            status: MultiAgentStatus::Completed,
        );

        return new GraphRunResult([$step]);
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

        return $this->run($input, $options);
    }
}
