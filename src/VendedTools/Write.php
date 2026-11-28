<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Sandbox\Sandbox;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class Write
{
    public static function create(
        ?Sandbox $sandbox = null,
        string $name = 'write',
        string $description = 'Create or overwrite a text file with the complete content. Files must use absolute paths.',
    ): FunctionTool {
        return FunctionTool::fromCallable(static function (string $path, string $content, ToolContext $context) use ($sandbox): string {
            FileToolPath::validate($path);
            FileToolPath::requireUtf8($content, $path);
            ($sandbox ?? $context->agent->sandbox())->writeText($path, $content);
            $count = $content === '' ? 0 : substr_count($content, "\n") + 1;

            return sprintf('Wrote %d %s to %s.', $count, $count === 1 ? 'line' : 'lines', $path);
        }, $name, $description);
    }
}
