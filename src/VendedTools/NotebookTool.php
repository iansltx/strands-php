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

final readonly class NotebookTool implements Tool
{
    public function __construct(private string $stateKey = 'notebook')
    {
    }

    public function name(): string
    {
        return 'notebook';
    }

    public function description(): string
    {
        return 'Read, write, list, and delete notes in agent app state.';
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec($this->name(), $this->description(), [
            'type' => 'object',
            'required' => ['action'],
            'properties' => [
                'action' => ['type' => 'string'],
                'key' => ['type' => 'string'],
                'value' => ['type' => ['string', 'object', 'array', 'null']],
            ],
        ]);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        yield from [];
        $input = is_array($context->toolUse->input) ? $context->toolUse->input : [];
        $notes = $context->agent->appState->get($this->stateKey, []);
        if (!is_array($notes)) {
            $notes = [];
        }
        $action = (string) ($input['action'] ?? 'list');
        $key = isset($input['key']) ? (string) $input['key'] : '';

        $content = match ($action) {
            'list' => new JsonBlock($notes),
            'read' => array_key_exists($key, $notes) ? new JsonBlock($notes[$key]) : new TextBlock(''),
            'write' => $this->write($context, $notes, $key, $input['value'] ?? null),
            'delete' => $this->delete($context, $notes, $key),
            default => new TextBlock('Error: unsupported notebook action.'),
        };
        $status = $action === 'write' || $action === 'delete' || $action === 'read' || $action === 'list' ? 'success' : 'error';

        return new ToolResultBlock($context->toolUse->toolUseId, $status, [$content]);
    }

    /** @param array<string, mixed> $notes */
    private function write(ToolContext $context, array $notes, string $key, mixed $value): JsonBlock|TextBlock
    {
        if ($key === '') {
            return new TextBlock('Error: key is required.');
        }
        $notes[$key] = $value;
        $context->agent->appState->set($this->stateKey, $notes);

        return new JsonBlock(['key' => $key, 'value' => $value]);
    }

    /** @param array<string, mixed> $notes */
    private function delete(ToolContext $context, array $notes, string $key): JsonBlock|TextBlock
    {
        if ($key === '') {
            return new TextBlock('Error: key is required.');
        }
        unset($notes[$key]);
        $context->agent->appState->set($this->stateKey, $notes);

        return new JsonBlock(['deleted' => $key]);
    }
}
