<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpTaskInputResponse
{
    /** @var array<string, mixed> */
    public array $value;

    /** @param array<string, mixed> $value */
    public function __construct(array $value)
    {
        if (array_key_exists('action', $value) && ($value['content'] ?? null) === []) {
            unset($value['content']);
        }
        $this->value = $value;
        if (array_key_exists('action', $value)) {
            if (!in_array($value['action'], ['accept', 'decline', 'cancel'], true)) {
                throw new \UnexpectedValueException('Invalid MCP task elicitation action.');
            }
            if (array_key_exists('content', $value) && !is_array($value['content'])) {
                throw new \UnexpectedValueException('Invalid MCP task elicitation content.');
            }
            return;
        }
        if (array_key_exists('roots', $value)) {
            if (!is_array($value['roots']) || !array_is_list($value['roots'])) {
                throw new \UnexpectedValueException('Invalid MCP task roots response.');
            }
            foreach ($value['roots'] as $root) {
                if (!is_array($root) || !is_string($root['uri'] ?? null) || !str_starts_with($root['uri'], 'file://') || (isset($root['name']) && !is_string($root['name']))) {
                    throw new \UnexpectedValueException('Invalid MCP task root URI.');
                }
            }
            return;
        }
        if (in_array($value['role'] ?? null, ['assistant', 'user'], true) && is_string($value['model'] ?? null)) {
            $content = $value['content'] ?? null;
            if (is_array($content)) {
                $blocks = array_is_list($content) ? $content : [$content];
                McpTaskPayload::validateContent($blocks);
                return;
            }
        }
        throw new \UnexpectedValueException('Invalid MCP task input response.');
    }
}
