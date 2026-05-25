<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Generator;
use Strands\Agent\InvokeOptions;
use Strands\Messages\ContentBlock;

interface MultiAgentOrchestrator
{
    public function id(): string;

    public function name(): string;

    public function description(): ?string;

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function run(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): MultiAgentRunResult;

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return Generator<int, object, mixed, MultiAgentRunResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator;
}
