<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Sandbox\Sandbox;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class Edit
{
    public static function create(
        ?Sandbox $sandbox = null,
        string $name = 'edit',
        string $description = 'Replace an exact string in a text file. old_str must appear exactly once. Files must use absolute paths.',
    ): FunctionTool {
        return FunctionTool::fromCallable(static function (
            string $path,
            string $old_str,
            string $new_str,
            ToolContext $context,
        ) use ($sandbox): string {
            FileToolPath::validate($path);
            if ($old_str === '') {
                throw new \InvalidArgumentException('old_str must not be empty.');
            }
            $active = $sandbox ?? $context->agent->sandbox();
            $content = $active->readText($path);
            FileToolPath::requireUtf8($content, $path);
            $count = substr_count($content, $old_str);
            if ($count !== 1) {
                throw new \InvalidArgumentException(sprintf('old_str appears %d times in %s; it must appear exactly once.', $count, $path));
            }
            $replacement = str_replace($old_str, $new_str, $content);
            FileToolPath::requireUtf8($replacement, $path);
            $active->writeText($path, $replacement);

            return sprintf('Edited %s.', $path);
        }, $name, $description);
    }
}
