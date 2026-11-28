<?php

declare(strict_types=1);

namespace Strands\VendedTools;

/** @internal */
final class FileToolPath
{
    public static function validate(string $path): void
    {
        if (
            str_contains($path, "\0") ||
            (!str_starts_with($path, '/') && preg_match('~^(?:[A-Za-z]:[/\\\\]|\\\\\\\\)~', $path) !== 1)
        ) {
            throw new \InvalidArgumentException(sprintf(
                "Use an absolute file path beginning with '/' or a Windows drive or UNC share, got '%s'.",
                $path,
            ));
        }

        if (preg_match('~(?:^|[/\\\\])\.\.(?:[/\\\\]|$)~', $path) === 1) {
            throw new \InvalidArgumentException('Invalid path: path traversal is not allowed.');
        }
    }

    public static function basename(string $path): string
    {
        return basename(str_replace('\\', '/', $path));
    }

    public static function requireUtf8(string $content, string $path): void
    {
        if (preg_match('//u', $content) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s is not UTF-8 text.', $path));
        }
    }
}
