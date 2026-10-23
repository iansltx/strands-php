<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** Wire validation before the provider-neutral, deliberately permissive content adapter. @internal */
final class McpTaskPayload
{
    /** @param array<string, mixed> $value */
    public static function toolResult(array $value): McpToolResult
    {
        if (array_key_exists('resultType', $value) && $value['resultType'] !== 'complete') {
            throw new \UnexpectedValueException('Invalid MCP task tool result discriminator.');
        }
        if (array_key_exists('isError', $value) && !is_bool($value['isError'])) {
            throw new \UnexpectedValueException('MCP task tool result isError must be boolean.');
        }
        if (!is_array($value['content'] ?? null) || !array_is_list($value['content'])) {
            throw new \UnexpectedValueException('MCP task tool result requires content.');
        }
        self::validateContent($value['content']);
        return McpToolResult::fromArray($value);
    }

    /** @param array<mixed> $blocks */
    public static function validateContent(array $blocks): void
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                throw new \UnexpectedValueException('Invalid MCP task content block.');
            }
            $valid = match ($block['type'] ?? null) {
                'text' => is_string($block['text'] ?? null),
                'image', 'audio' => is_string($block['data'] ?? null) && is_string($block['mimeType'] ?? null),
                'resource_link' => is_string($block['uri'] ?? null) && is_string($block['name'] ?? null),
                'resource' => is_array($block['resource'] ?? null) && is_string($block['resource']['uri'] ?? null)
                    && (is_string($block['resource']['text'] ?? null) || is_string($block['resource']['blob'] ?? null)),
                'tool_use' => is_string($block['id'] ?? null) && is_string($block['name'] ?? null) && is_array($block['input'] ?? null),
                'tool_result' => is_string($block['toolUseId'] ?? null) && is_array($block['content'] ?? null),
                default => false,
            };
            if (!$valid) {
                throw new \UnexpectedValueException('Invalid MCP task content block.');
            }
        }
    }
}
