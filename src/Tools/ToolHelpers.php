<?php

declare(strict_types=1);

namespace Strands\Tools;

use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;

final class ToolHelpers
{
    public static function noopTool(): FunctionTool
    {
        return new FunctionTool(
            name: "noop",
            description: "This is a fake tool that MUST be completely ignored.",
            inputSchema: ["type" => "object", "properties" => [], "required" => []],
            handler: static fn(): string => "You MUST NOT use this tool. Respond DIRECTLY to the user.",
        );
    }

    /**
     * Generate error ToolResult blocks for tool uses that were interrupted before execution completed.
     *
     * @param list<string> $toolUseIds
     * @return list<ToolResultBlock>
     */
    public static function generateMissingToolResultContent(
        array $toolUseIds,
    ): array {
        return array_map(
            static fn(string $toolUseId): ToolResultBlock => new ToolResultBlock(
                toolUseId: $toolUseId,
                status: "error",
                content: [new TextBlock("Tool was interrupted.")],
            ),
            $toolUseIds,
        );
    }
}
