<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Generator;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

final readonly class FileEditorTool implements Tool
{
    public function __construct(private string $rootDirectory)
    {
    }

    public function name(): string
    {
        return 'file_editor';
    }

    public function description(): string
    {
        return 'View, create, replace, insert into, and delete files under an allowed root directory.';
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec($this->name(), $this->description(), [
            'type' => 'object',
            'required' => ['action', 'path'],
            'properties' => [
                'action' => ['type' => 'string'],
                'path' => ['type' => 'string'],
                'content' => ['type' => 'string'],
                'line' => ['type' => 'integer'],
            ],
        ]);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        yield from [];
        $input = is_array($context->toolUse->input) ? $context->toolUse->input : [];
        $action = (string) ($input['action'] ?? 'view');
        $path = $this->resolve((string) ($input['path'] ?? ''));
        $content = (string) ($input['content'] ?? '');

        try {
            $block = match ($action) {
                'view' => new TextBlock(is_file($path) ? (string) file_get_contents($path) : ''),
                'create', 'replace' => $this->write($path, $content),
                'insert' => $this->insert($path, (int) ($input['line'] ?? 1), $content),
                'delete' => $this->delete($path),
                default => new TextBlock('Error: unsupported file editor action.'),
            };
            $status = str_starts_with($block instanceof TextBlock ? $block->text : '', 'Error:') ? 'error' : 'success';

            return new ToolResultBlock($context->toolUse->toolUseId, $status, [$block]);
        } catch (\Throwable $exception) {
            return new ToolResultBlock($context->toolUse->toolUseId, 'error', [new TextBlock('Error: ' . $exception->getMessage())], $exception);
        }
    }

    private function resolve(string $path): string
    {
        if ($path === '') {
            throw new \InvalidArgumentException('path is required.');
        }
        $root = realpath($this->rootDirectory);
        if ($root === false) {
            throw new \InvalidArgumentException('root directory does not exist.');
        }
        $candidate = $root . DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR);
        $directory = dirname($candidate);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('unable to create parent directory.');
        }
        $realDirectory = realpath($directory);
        if ($realDirectory === false || !str_starts_with($realDirectory, $root)) {
            throw new \InvalidArgumentException('path escapes root directory.');
        }

        return $candidate;
    }

    private function write(string $path, string $content): JsonBlock
    {
        file_put_contents($path, $content);

        return new JsonBlock(['path' => $path, 'bytes' => strlen($content)]);
    }

    private function insert(string $path, int $line, string $content): JsonBlock
    {
        $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : [];
        if ($lines === false) {
            $lines = [];
        }
        $index = max(0, min(count($lines), $line - 1));
        array_splice($lines, $index, 0, [$content]);
        file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL);

        return new JsonBlock(['path' => $path, 'line' => $line]);
    }

    private function delete(string $path): JsonBlock
    {
        if (is_file($path)) {
            unlink($path);
        }

        return new JsonBlock(['path' => $path, 'deleted' => true]);
    }
}
