<?php

declare(strict_types=1);

namespace Strands\Tools;

final class ToolName
{
    public const MAX_LENGTH = 64;

    public static function isValid(string $name): bool
    {
        return $name !== "" &&
            strlen($name) <= self::MAX_LENGTH &&
            preg_match('/^[a-zA-Z0-9_-]+$/', $name) === 1;
    }

    public static function assertValid(string $name): void
    {
        if ($name === "" || preg_match('/^[a-zA-Z0-9_-]+$/', $name) !== 1) {
            throw new InvalidToolUseNameException(
                sprintf("tool_name=<%s> | invalid tool name pattern", $name),
            );
        }

        if (strlen($name) > self::MAX_LENGTH) {
            throw new InvalidToolUseNameException(
                sprintf(
                    "tool_name=<%s>, tool_name_max_length=<%d> | invalid tool name length",
                    $name,
                    self::MAX_LENGTH,
                ),
            );
        }
    }
}
