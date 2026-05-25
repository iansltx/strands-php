<?php

declare(strict_types=1);

namespace Strands\Agent;

use Generator;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

interface ToolExecutor
{
    /**
     * @param list<ToolUseBlock> $toolUses
     * @param list<ToolResultBlock> $initialResults
     * @param callable(ToolUseBlock, int, list<ToolResultBlock>): Generator<int, object, mixed, ToolResultBlock|AgentResult> $execute
     * @return Generator<int, object, mixed, list<ToolResultBlock>|AgentResult>
     */
    public function execute(
        array $toolUses,
        array $initialResults,
        callable $execute,
    ): Generator;
}
