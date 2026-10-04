<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Messages\ContentBlock;
use Strands\Support\Json;

/**
 * Maps content into the OpenTelemetry GenAI content-parts format used by the
 * latest semantic conventions.
 *
 * Mirrors upstream strands-py Tracer::_map_content_blocks_to_otel_parts and
 * _serialized_system_instructions: content blocks become `parts` entries with a
 * semantic `type` (text, tool_call, tool_call_response, interrupt_response) and any
 * other block contributes one entry per key with the key as type and the value as
 * content (e.g. cachePoint).
 */
final class ContentParts
{
    /**
     * Serialized system instructions, or null when there is no system prompt.
     *
     * @param string|list<ContentBlock>|list<array<string, mixed>>|null $systemPrompt
     */
    public static function systemInstructions(string|array|null $systemPrompt): ?string
    {
        $blocks = self::blocksFrom($systemPrompt);
        if ($blocks === []) {
            return null;
        }

        return Json::encode(self::mapBlocks($blocks));
    }

    /**
     * Map content-block dictionaries to OpenTelemetry parts entries.
     *
     * @param list<array<string, mixed>> $blocks
     * @return list<array<string, mixed>>
     */
    public static function mapBlocks(array $blocks): array
    {
        $parts = [];
        foreach ($blocks as $block) {
            if ($block === []) {
                continue;
            }

            $interrupt = $block['interruptResponse'] ?? null;
            if (is_array($interrupt)) {
                $parts[] = [
                    'type' => 'interrupt_response',
                    'id' => $interrupt['interruptId'] ?? '',
                    'response' => $interrupt['response'] ?? null,
                ];
                continue;
            }

            if (isset($block['text'])) {
                $parts[] = ['type' => 'text', 'content' => $block['text']];
                continue;
            }

            $toolUse = $block['toolUse'] ?? null;
            if (is_array($toolUse)) {
                $parts[] = [
                    'type' => 'tool_call',
                    'name' => $toolUse['name'] ?? '',
                    'id' => $toolUse['toolUseId'] ?? '',
                    'arguments' => $toolUse['input'] ?? [],
                ];
                continue;
            }

            $toolResult = $block['toolResult'] ?? null;
            if (is_array($toolResult)) {
                $parts[] = [
                    'type' => 'tool_call_response',
                    'id' => $toolResult['toolUseId'] ?? '',
                    'response' => $toolResult['content'] ?? [],
                ];
                continue;
            }

            foreach ($block as $key => $value) {
                $parts[] = ['type' => (string) $key, 'content' => $value];
            }
        }

        return $parts;
    }

    /**
     * @param string|list<ContentBlock>|list<array<string, mixed>>|null $systemPrompt
     * @return list<array<string, mixed>>
     */
    private static function blocksFrom(string|array|null $systemPrompt): array
    {
        if (!is_array($systemPrompt)) {
            return $systemPrompt === null ? [] : [['text' => $systemPrompt]];
        }

        $blocks = [];
        foreach ($systemPrompt as $block) {
            if ($block instanceof ContentBlock) {
                $blocks[] = $block->toArray();
                continue;
            }

            if (is_array($block)) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }
}
