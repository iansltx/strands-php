<?php

declare(strict_types=1);

namespace Strands\Tools;

use Strands\Messages\ToolUseBlock;

final class ToolUseValidator
{
    /** @param ToolUseBlock|array<string, mixed> $toolUse */
    public static function validate(ToolUseBlock|array $toolUse): void
    {
        self::validateName($toolUse);
    }

    /** @param ToolUseBlock|array<string, mixed> $toolUse */
    public static function validateName(ToolUseBlock|array $toolUse): void
    {
        if ($toolUse instanceof ToolUseBlock) {
            ToolName::assertValid($toolUse->name);

            return;
        }

        if (!array_key_exists("name", $toolUse)) {
            throw new InvalidToolUseNameException("tool name missing");
        }

        $name = $toolUse["name"];
        if (!is_string($name)) {
            throw new InvalidToolUseNameException("tool name must be a string");
        }

        ToolName::assertValid($name);
    }
}
