<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Generator;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolName;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

final readonly class NotebookTool implements Tool
{
    public const string DESCRIPTION = 'Manage text notebooks for note-taking and documentation. Create, list, read, write, or clear notebooks. '
        . 'Write with new_str to append, old_str and new_str to replace, or insert_line and new_str to insert.';

    public function __construct(
        private string $stateKey = 'notebooks',
        private string $name = 'notebook',
        private string $description = self::DESCRIPTION,
        private int $maxNotebookSizeBytes = 1_048_576,
    ) {
        ToolName::assertValid($name);
        if ($maxNotebookSizeBytes < 1) {
            throw new \InvalidArgumentException('The maximum notebook size must be positive.');
        }
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec($this->name(), $this->description(), [
            'type' => 'object',
            'required' => ['mode'],
            'properties' => [
                'mode' => ['type' => 'string', 'enum' => ['create', 'list', 'read', 'write', 'clear']],
                'name' => ['type' => 'string', 'description' => 'The notebook name. Defaults to default.'],
                'new_str' => ['type' => 'string'],
                'old_str' => ['type' => 'string'],
                'insert_line' => ['type' => ['integer', 'string'], 'description' => 'Line number or search text. Negative numbers count from the end.'],
                'read_range' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 2, 'maxItems' => 2],
            ],
        ]);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        yield from [];
        $input = is_array($context->toolUse->input) ? $context->toolUse->input : [];
        if (!array_key_exists('mode', $input) && array_key_exists('action', $input)) {
            return $this->legacyOperation($context, $input);
        }

        try {
            $text = $this->operate($context, $input);
        } catch (\InvalidArgumentException $error) {
            return new ToolResultBlock($context->toolUse->toolUseId, 'error', [new TextBlock($error->getMessage())]);
        }

        return new ToolResultBlock($context->toolUse->toolUseId, 'success', [new TextBlock($text)]);
    }

    /** @param array<array-key, mixed> $input */
    private function operate(ToolContext $context, array $input): string
    {
        $mode = $input['mode'] ?? null;
        if (!in_array($mode, ['create', 'list', 'read', 'write', 'clear'], true)) {
            throw new \InvalidArgumentException('Notebook mode must be create, list, read, write, or clear.');
        }
        $name = $input['name'] ?? 'default';
        $new = $input['new_str'] ?? $input['newStr'] ?? null;
        $old = $input['old_str'] ?? $input['oldStr'] ?? null;
        $line = $input['insert_line'] ?? $input['insertLine'] ?? null;
        if (!is_string($name) || ($new !== null && !is_string($new)) || ($old !== null && !is_string($old))) {
            throw new \InvalidArgumentException('Notebook name, new_str, and old_str must be strings.');
        }
        if ($line !== null && !is_int($line) && !is_string($line)) {
            throw new \InvalidArgumentException('insert_line must be an integer or string.');
        }
        $state = $context->agent->appState;
        $notes = $state->get($this->stateKey);
        if ($notes === null && $this->stateKey === 'notebooks') {
            $legacy = $state->get('notebook');
            $notes = is_array($legacy) ? array_filter($legacy, is_string(...)) : null;
        }
        $notes = $notes instanceof \stdClass ? get_object_vars($notes) : ($notes ?? []);
        if (!is_array($notes) || !array_all($notes, static fn (mixed $note): bool => is_string($note))) {
            throw new \InvalidArgumentException('Malformed notebooks state. Notebook contents must be strings.');
        }
        $notes = $notes === [] ? ['default' => ''] : $notes;
        $content = $notes[$name] ?? '';
        if ($mode === 'list') {
            $lines = [];
            foreach ($notes as $key => $note) {
                $status = $note === '' ? 'Empty' : (substr_count($note, "\n") + 1) . ' lines';
                $lines[] = "- {$key}: {$status}";
            }

            return "Available notebooks:\n" . implode("\n", $lines);
        }
        if ($mode !== 'create' && !array_key_exists($name, $notes)) {
            throw new \InvalidArgumentException("Notebook '{$name}' not found");
        }
        if ($mode === 'read') {
            return self::read($name, $content, $input['read_range'] ?? $input['readRange'] ?? null);
        }

        [$content, $result] = match ($mode) {
            'create' => [$new ?? '', "Created notebook '{$name}'" . ($new === null || $new === '' ? ' (empty)' : ' with specified content')],
            'clear' => ['', "Cleared notebook '{$name}'"],
            default => self::writeText($name, $content, $old, $new, $line),
        };
        if ($mode !== 'clear' && strlen($content) > $this->maxNotebookSizeBytes) {
            throw new \InvalidArgumentException(sprintf(
                "Notebook '%s' content (%d bytes) would exceed maximum of %d bytes",
                $name,
                strlen($content),
                $this->maxNotebookSizeBytes,
            ));
        }
        $notes[$name] = $content;
        $state->set($this->stateKey, $notes);

        return $result;
    }

    private static function read(string $name, string $content, mixed $range): string
    {
        if ($range === null) {
            return $content === '' ? "Notebook '{$name}' is empty" : $content;
        }
        if (!is_array($range) || !array_is_list($range) || count($range) !== 2 || !is_int($range[0]) || !is_int($range[1])) {
            throw new \InvalidArgumentException('read_range must be a list of two integers.');
        }
        [$start, $end] = $range;
        $lines = explode("\n", $content);
        $count = count($lines);
        $first = max(1, $start < 0 ? $count + $start + 1 : $start);
        $last = min($count, $end < 0 ? $count + $end + 1 : $end);
        $selected = [];
        for ($number = $first; $number <= $last; $number++) {
            $selected[] = "{$number}: " . $lines[$number - 1];
        }

        return $selected === [] ? "No lines found in range [{$start}, {$end}]. Notebook '{$name}' has {$count} line(s)." : implode("\n", $selected);
    }

    /** @return array{string, string} */
    private static function writeText(string $name, string $content, ?string $old, ?string $new, int|string|null $line): array
    {
        if ($new === null || ($old !== null && $line !== null)) {
            throw new \InvalidArgumentException('Write requires new_str and accepts either old_str or insert_line.');
        }
        if ($old !== null) {
            $position = strpos($content, $old);
            if ($position === false) {
                throw new \InvalidArgumentException("String '{$old}' not found in notebook '{$name}'");
            }

            return [substr_replace($content, $new, $position, strlen($old)), "Replaced text in notebook '{$name}'"];
        }
        if ($line === null) {
            if ($new === '') {
                return [$content, "No changes made to notebook '{$name}'"];
            }
            $separator = $content !== '' && !str_ends_with($content, "\n") ? "\n" : '';

            return [$content . $separator . $new, "Appended text to notebook '{$name}'"];
        }
        $lines = explode("\n", $content);
        if (is_string($line)) {
            $index = array_find_key($lines, static fn (string $text): bool => str_contains($text, $line));
            if ($index === null) {
                throw new \InvalidArgumentException("Text '{$line}' not found in notebook '{$name}'");
            }
        } else {
            $index = $line < 0 ? count($lines) + $line : $line - 1;
        }
        if ($index < -1 || $index > count($lines)) {
            throw new \InvalidArgumentException('Line number out of range');
        }
        array_splice($lines, $index + 1, 0, [$new]);

        return [implode("\n", $lines), sprintf("Inserted text at line %d in notebook '%s'", $index + 2, $name)];
    }

    /** @param array<array-key, mixed> $input */
    private function legacyOperation(ToolContext $context, array $input): ToolResultBlock
    {
        $stateKey = $this->stateKey === 'notebooks' ? 'notebook' : $this->stateKey;
        $notes = $context->agent->appState->get($stateKey, []);
        if (!is_array($notes)) {
            $notes = [];
        }
        $action = (string) ($input['action'] ?? 'list');
        $key = isset($input['key']) ? (string) $input['key'] : '';

        $content = match ($action) {
            'list' => new JsonBlock($notes),
            'read' => array_key_exists($key, $notes) ? new JsonBlock($notes[$key]) : new TextBlock(''),
            'write' => $this->write($context, $stateKey, $notes, $key, $input['value'] ?? null),
            'delete' => $this->delete($context, $stateKey, $notes, $key),
            default => new TextBlock('Error: unsupported notebook action.'),
        };
        $status = $action === 'write' || $action === 'delete' || $action === 'read' || $action === 'list' ? 'success' : 'error';

        return new ToolResultBlock($context->toolUse->toolUseId, $status, [$content]);
    }

    /** @param array<string, mixed> $notes */
    private function write(ToolContext $context, string $stateKey, array $notes, string $key, mixed $value): JsonBlock|TextBlock
    {
        if ($key === '') {
            return new TextBlock('Error: key is required.');
        }
        $notes[$key] = $value;
        $context->agent->appState->set($stateKey, $notes);

        return new JsonBlock(['key' => $key, 'value' => $value]);
    }

    /** @param array<string, mixed> $notes */
    private function delete(ToolContext $context, string $stateKey, array $notes, string $key): JsonBlock|TextBlock
    {
        if ($key === '') {
            return new TextBlock('Error: key is required.');
        }
        unset($notes[$key]);
        $context->agent->appState->set($stateKey, $notes);

        return new JsonBlock(['deleted' => $key]);
    }
}
