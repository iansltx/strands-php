<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Sandbox\FileInfo;
use Strands\Sandbox\Sandbox;
use Strands\Sandbox\SandboxPathNotFoundError;
use Strands\Sandbox\SandboxPermissionError;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class FileEditor
{
    public const string DESCRIPTION = 'Filesystem editor for viewing, creating, and editing files. Supports view with line ranges, create, str_replace, and insert. Files must use absolute paths.';
    private const int MAX_BYTES = 1_048_576;
    private const int SNIPPET_LINES = 4;

    #[\Deprecated('Use the Read, Write, and Edit tools.')]
    public static function make(?Sandbox $sandbox = null, string $name = 'file_editor', string $description = self::DESCRIPTION): FunctionTool
    {
        return self::tool($sandbox, $name, $description);
    }

    /** @internal Retains the existing remote sandbox tool contract. */
    public static function forSandbox(Sandbox $sandbox, string $description): FunctionTool
    {
        return self::tool($sandbox, 'sandbox_file_editor', $description);
    }

    private static function tool(?Sandbox $sandbox, string $name, string $description): FunctionTool
    {
        return new FunctionTool($name, $description, [
            'type' => 'object',
            'required' => ['command', 'path'],
            'properties' => [
                'command' => ['type' => 'string', 'enum' => ['view', 'create', 'str_replace', 'insert']],
                'path' => ['type' => 'string', 'description' => 'Absolute path to the file or directory.'],
                'file_text' => ['type' => ['string', 'null'], 'description' => 'Content for the create command.'],
                'view_range' => ['type' => ['array', 'null'], 'items' => ['type' => 'integer'], 'minItems' => 2, 'maxItems' => 2,
                    'description' => 'First and last line, counted from one. Use -1 for the last line in the file.'],
                'old_str' => ['type' => ['string', 'null'], 'description' => 'Exact unique text to replace.'],
                'new_str' => ['type' => ['string', 'null'], 'description' => 'Text to insert or substitute.'],
                'insert_line' => ['type' => ['integer', 'null'], 'description' => 'Number of lines before the insertion.'],
            ],
        ], static function (array $input, ToolContext $context) use ($sandbox): string {
            /** @var array{command: string, path: string, file_text?: ?string, view_range?: ?array{int, int}, old_str?: ?string, new_str?: ?string, insert_line?: ?int} $input */
            $active = $sandbox ?? $context->agent->sandbox();
            $path = $input['path'];
            if (!str_starts_with($path, '/')) {
                throw new \InvalidArgumentException('Use an absolute file path beginning with /.');
            }
            FileToolPath::validate($path);
            $path = rtrim($path, '/\\') ?: '/';
            $entry = self::find($active, $path);
            if ($input['command'] === 'create') {
                if ($entry !== null) {
                    throw new \InvalidArgumentException('A file or directory already exists at ' . $path . '.');
                }
                $active->writeText($path, $input['file_text'] ?? throw new \InvalidArgumentException('file_text is required for create.'));

                return 'File created successfully at ' . $path . '.';
            }
            if ($entry === null) {
                throw new SandboxPathNotFoundError($path);
            }
            if ($entry->isDir === true) {
                if ($input['command'] !== 'view' || isset($input['view_range'])) {
                    throw new \InvalidArgumentException('Directories support view without a line range.');
                }

                return self::directory($active, $path);
            }
            $text = $active->readText($path);
            FileToolPath::requireUtf8($text, $path);
            if (strlen($text) > self::MAX_BYTES) {
                throw new \InvalidArgumentException('The file exceeds the maximum editor size of 1048576 bytes.');
            }

            return match ($input['command']) {
                'view' => self::view($path, $text, $input['view_range'] ?? null),
                'str_replace' => self::replace($active, $path, $text, $input['old_str'] ?? '', $input['new_str'] ?? ''),
                'insert' => self::insert($active, $path, $text, $input['insert_line'] ?? null, $input['new_str'] ?? null),
                default => throw new \InvalidArgumentException('Unsupported editor command.'),
            };
        });
    }

    private static function find(Sandbox $sandbox, string $path): ?FileInfo
    {
        if ($path === '/') {
            return new FileInfo('/', true);
        }
        try {
            foreach ($sandbox->listFiles(dirname($path)) as $entry) {
                if ($entry->name === basename($path)) {
                    return $entry;
                }
            }
        } catch (SandboxPathNotFoundError) {
            return null;
        }

        return null;
    }

    private static function directory(Sandbox $sandbox, string $path): string
    {
        $entries = self::visiblePaths($sandbox, rtrim($path, '/'), '', 2);
        sort($entries, SORT_STRING);

        return "Files and directories up to two levels deep in {$path}, excluding hidden items:\n" . implode("\n", $entries) . "\n";
    }

    /** @return list<string> */
    private static function visiblePaths(Sandbox $sandbox, string $root, string $relative, int $depth): array
    {
        try {
            $entries = $sandbox->listFiles(($root . $relative) ?: '/');
        } catch (SandboxPathNotFoundError | SandboxPermissionError) {
            return [];
        }
        $paths = [];
        foreach ($entries as $entry) {
            if (str_starts_with($entry->name, '.')) {
                continue;
            }
            $path = $relative . '/' . $entry->name;
            $paths[] = substr($path, 1);
            if ($entry->isDir === true && $depth > 0) {
                array_push($paths, ...self::visiblePaths($sandbox, $root, $path, $depth - 1));
            }
        }

        return $paths;
    }

    /** @param array{int, int}|null $range */
    private static function view(string $path, string $text, ?array $range): string
    {
        $lines = explode("\n", $text);
        [$start, $end] = $range ?? [1, -1];
        if ($start < 1 || $start > count($lines) || ($end !== -1 && ($end < $start || $end > count($lines)))) {
            throw new \InvalidArgumentException('The view_range is outside the file or in descending order.');
        }
        $lines = array_slice($lines, $start - 1, $end === -1 ? null : $end - $start + 1);

        return self::numberedLines($lines, $path, $start);
    }

    private static function replace(Sandbox $sandbox, string $path, string $text, string $old, string $new): string
    {
        if ($old === '') {
            throw new \InvalidArgumentException('old_str is required and must be nonempty for str_replace.');
        }
        $offset = strpos($text, $old);
        if ($offset === false || substr_count($text, $old) !== 1) {
            throw new \InvalidArgumentException('old_str must appear exactly once in ' . $path . '.');
        }
        $line = substr_count(substr($text, 0, $offset), "\n");
        $updated = substr_replace($text, $new, $offset, strlen($old));
        $sandbox->writeText($path, $updated);

        return self::editResult($path, explode("\n", $updated), $line, substr_count($new, "\n") + 1);
    }

    private static function insert(Sandbox $sandbox, string $path, string $text, ?int $before, ?string $new): string
    {
        if ($before === null || $new === null) {
            throw new \InvalidArgumentException('insert_line and new_str are required for insert.');
        }
        $lines = explode("\n", $text);
        if ($before < 0 || $before > count($lines)) {
            throw new \InvalidArgumentException('insert_line is outside the file.');
        }
        $inserted = explode("\n", $new);
        if ($text === '') {
            $lines = $inserted;
        } else {
            array_splice($lines, $before, 0, $inserted);
        }
        $sandbox->writeText($path, implode("\n", $lines));

        return self::editResult($path, $lines, $before, count($inserted));
    }

    /** @param list<string> $lines */
    private static function editResult(string $path, array $lines, int $line, int $inserted): string
    {
        $start = max(0, $line - self::SNIPPET_LINES);
        $window = array_slice($lines, $start, $line - $start + $inserted + self::SNIPPET_LINES);

        return "The file {$path} has been edited. " . self::numberedLines($window, 'a snippet of ' . $path, $start + 1);
    }

    /** @param list<string> $lines */
    private static function numberedLines(array $lines, string $label, int $start): string
    {
        foreach ($lines as $index => $line) {
            $lines[$index] = sprintf('%6d  %s', $index + $start, str_replace("\t", '        ', $line));
        }

        return "Here's the result of running `cat -n` on {$label}:\n" . implode("\n", $lines) . "\n";
    }
}
