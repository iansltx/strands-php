<?php

declare(strict_types=1);

namespace Strands\Agent;

use Generator;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

final class SequentialToolExecutor implements ToolExecutor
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
    ): Generator {
        $toolResults = array_values($initialResults);

        foreach ($toolUses as $index => $toolUse) {
            $result = yield from $execute($toolUse, $index, $toolResults);
            if ($result instanceof AgentResult) {
                return $result;
            }

            $toolResults[] = $result;
        }

        return $toolResults;
    }
}
