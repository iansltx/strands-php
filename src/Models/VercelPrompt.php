<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Support\Json;
use Strands\Support\Media;
use Strands\Tools\ToolSpec;

/** @internal */
final class VercelPrompt
{
    /**
     * @param list<Message> $messages
     * @param string|list<ContentBlock>|null $systemPrompt
     * @return list<array{role: string, content: string|list<array<string, mixed>>, providerOptions?: array<string, mixed>}>
     */
    public static function format(array $messages, string|array|null $systemPrompt): array
    {
        if (is_array($systemPrompt)) {
            $text = '';
            foreach ($systemPrompt as $block) {
                if ($block instanceof TextBlock) {
                    $text .= $block->text;
                }
            }
            $systemPrompt = $text;
        }

        $prompt = $systemPrompt === null || $systemPrompt === '' ? [] : [['role' => 'system', 'content' => $systemPrompt]];
        $toolNames = [];
        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolUseBlock) {
                    $toolNames[$block->toolUseId] = $block->name;
                }
            }
        }

        foreach ($messages as $message) {
            $parts = [];
            foreach ($message->content as $block) {
                if ($message->role === Role::User && $block instanceof ToolResultBlock) {
                    $prompt[] = ['role' => 'tool', 'content' => [[
                        'type' => 'tool-result',
                        'toolCallId' => $block->toolUseId,
                        'toolName' => $toolNames[$block->toolUseId] ?? '',
                        'output' => self::toolOutput($block),
                    ]]];
                    continue;
                }
                array_push($parts, ...self::parts($block, $message->role));
            }
            if ($parts !== []) {
                $prompt[] = ['role' => $message->role->value, 'content' => $parts];
            }
        }

        return $prompt;
    }

    /** @return array{type: string, name: string, description: string, inputSchema: array<string, mixed>} */
    public static function tool(ToolSpec $tool): array
    {
        $schema = $tool->inputSchema === [] ? ['type' => 'object'] : $tool->inputSchema;
        if (($schema['type'] ?? null) === 'object' && ($schema['properties'] ?? []) === []) {
            $schema['properties'] = new \stdClass();
        }

        return ['type' => 'function', 'name' => $tool->name, 'description' => $tool->description, 'inputSchema' => $schema];
    }

    /** @return list<array<string, mixed>> */
    private static function parts(ContentBlock $block, Role $role): array
    {
        return match (true) {
            $block instanceof TextBlock => [self::text($block->text)],
            $block instanceof ImageBlock, $block instanceof DocumentBlock, $block instanceof VideoBlock => self::media($block),
            $role === Role::Assistant && $block instanceof ReasoningBlock && $block->text !== null && $block->text !== '' => [
                ['type' => 'reasoning', 'text' => $block->text],
            ],
            $role === Role::Assistant && $block instanceof ToolUseBlock => [[
                'type' => 'tool-call',
                'toolCallId' => $block->toolUseId,
                'toolName' => $block->name,
                'input' => $block->input === [] ? new \stdClass() : $block->input,
            ]],
            default => [],
        };
    }

    /** @return array{type: string, value: string|list<array<string, mixed>>} */
    private static function toolOutput(ToolResultBlock $block): array
    {
        if ($block->status === 'error') {
            $text = [];
            foreach ($block->content as $content) {
                if ($content instanceof TextBlock) {
                    $text[] = $content->text;
                }
            }
            $text = implode("\n", $text);

            return ['type' => 'error-text', 'value' => $text === '' ? 'Tool execution failed' : $text];
        }

        $parts = [];
        foreach ($block->content as $content) {
            if ($content instanceof JsonBlock) {
                $parts[] = self::text(Json::encode($content->json));
            } else {
                array_push($parts, ...self::partsForToolResult($content));
            }
        }

        return ['type' => 'content', 'value' => $parts];
    }

    /** @return list<array<string, mixed>> */
    private static function partsForToolResult(ContentBlock $block): array
    {
        if ($block instanceof ImageBlock || $block instanceof DocumentBlock || $block instanceof VideoBlock) {
            return self::media($block, true);
        }

        return $block instanceof TextBlock ? [self::text($block->text)] : [];
    }

    /** @return list<array<string, mixed>> */
    private static function media(ImageBlock|DocumentBlock|VideoBlock $block, bool $toolResult = false): array
    {
        $source = $block->source;
        $category = match (true) {
            $block instanceof ImageBlock => 'image',
            $block instanceof VideoBlock => 'video',
            default => 'application',
        };
        $mime = Media::mimeTypeForFormat($block->format, $category . '/' . $block->format);
        if (isset($source['bytes'])) {
            return [['type' => $toolResult ? 'file-data' : 'file', 'data' => base64_encode($source['bytes']), 'mediaType' => $mime]];
        }
        if (isset($source['url'])) {
            return $toolResult
                ? [self::text($source['url'])]
                : [['type' => 'file', 'data' => ['url' => $source['url']], 'mediaType' => $mime]];
        }
        if (isset($source['text'])) {
            return [self::text($source['text'])];
        }

        return array_map(static fn (array $part): array => self::text($part['text']), $source['content'] ?? []);
    }

    /** @return array{type: string, text: string} */
    private static function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }
}
