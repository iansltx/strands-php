<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Agent\Agent;
use Strands\Injection\InjectionContext;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Role;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolProvider;

/**
 * @phpstan-type TodoItem array{content: string, activeForm: string, status: 'pending'|'in_progress'|'completed'}
 */
final readonly class Todos implements Plugin, RuntimePlugin, ToolProvider
{
    private const string TOOL = 'todo_write';

    public function __construct(
        private string $pluginName = 'strands:todos',
        private string $stateKey = 'todos',
        private int $reminderInterval = 10,
    ) {
        if ($reminderInterval < 1) {
            throw new \InvalidArgumentException('The todo reminder interval must be positive.');
        }
    }

    public function name(): string
    {
        return $this->pluginName;
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    public function initialize(Agent $agent): void
    {
        if ($agent->toolRegistry()->get(self::TOOL) !== null) {
            throw new \InvalidArgumentException('Tool todo_write is already registered.');
        }
        foreach ($this->tools() as $tool) {
            $agent->toolRegistry()->registerTool($tool);
        }
        (new ContextInjector($this->reminder(...), $this->injectorName(), $this->isDue(...)))->initialize($agent);
    }

    /** @return list<FunctionTool> */
    public function tools(): array
    {
        return [new FunctionTool(
            self::TOOL,
            'Maintain a structured task list for multi-step work. Keep at most one item in progress. Use an empty list to clear it.',
            [
                'type' => 'object',
                'required' => ['todos'],
                'properties' => ['todos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['content', 'activeForm', 'status'],
                        'properties' => [
                            'content' => ['type' => 'string'],
                            'activeForm' => ['type' => 'string'],
                            'status' => ['type' => 'string', 'enum' => ['pending', 'in_progress', 'completed']],
                        ],
                    ],
                ]],
            ],
            $this->write(...),
        )];
    }

    /** @param array<string, mixed> $input */
    private function write(array $input, ToolContext $context): string
    {
        $todos = self::items($input['todos'] ?? null);
        $state = $context->agent->appState;
        if ($todos === []) {
            $state->delete($this->stateKey);

            return 'Todo list cleared';
        }
        $state->set($this->stateKey, $todos);
        $remaining = count($todos) - count(array_filter($todos, static fn(array $item): bool => $item['status'] === 'completed'));

        return sprintf("%d todos remaining\n%s", $remaining, self::render($todos));
    }

    private function injectorName(): string
    {
        return $this->pluginName . ':injector';
    }

    private function isDue(InjectionContext $context): bool
    {
        if (self::items($context->state->get($this->stateKey)) === []) {
            return false;
        }
        $calls = 0;
        foreach (array_reverse($context->messages) as $message) {
            foreach ($message->content as $block) {
                if (
                    ($block instanceof InjectedBlock && $block->source === $this->injectorName()) ||
                    ($block instanceof ToolUseBlock && $block->name === self::TOOL)
                ) {
                    return $calls >= $this->reminderInterval;
                }
            }
            if ($message->role === Role::Assistant) {
                $calls++;
            }
        }

        return true;
    }

    private function reminder(InjectionContext $context): ?string
    {
        $todos = self::items($context->state->get($this->stateKey));
        if ($todos === []) {
            return null;
        }

        return "<system-reminder>\nYour current todo list:\n" . self::render($todos)
            . "\nKeep it up to date with todo_write as you work.\n</system-reminder>";
    }

    /** @param list<TodoItem> $todos */
    private static function render(array $todos): string
    {
        return implode("\n", array_map(static function (array $item): string {
            $label = $item['status'] === 'in_progress' && $item['activeForm'] !== '' ? $item['activeForm'] : $item['content'];

            return sprintf('  [%s] %s', $item['status'], $label);
        }, $todos));
    }

    /** @return list<TodoItem> */
    private static function items(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_array($item) || !is_string($item['content'] ?? null) || !is_string($item['activeForm'] ?? null)) {
                continue;
            }
            $status = $item['status'] ?? null;
            if ($status === 'pending' || $status === 'in_progress' || $status === 'completed') {
                $items[] = ['content' => $item['content'], 'activeForm' => $item['activeForm'], 'status' => $status];
            }
        }

        return $items;
    }
}
