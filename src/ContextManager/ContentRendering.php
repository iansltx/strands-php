<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Messages\AudioBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\GuardContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Session\SessionCodec;
use Strands\Support\Json;

/** @internal Converts archived and summarized content to model input blocks. */
final class ContentRendering
{
    /**
     * @param list<Message> $messages
     * @return list<ContentBlock>
     */
    public static function flattenMessages(array $messages, bool $preserveAllMedia = false): array
    {
        $toolNames = [];
        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolUseBlock) {
                    $toolNames[$block->toolUseId] = $block->name;
                }
            }
        }
        $blocks = [];
        foreach ($messages as $message) {
            $content = [];
            foreach ($message->content as $block) {
                if ($block instanceof ToolUseBlock) {
                    $input = Json::encode(SessionCodec::encode($block->input === [] ? new \stdClass() : $block->input));
                    $content[] = new TextBlock('[tool call: ' . $block->name . '] ' . $input);
                } elseif ($block instanceof ToolResultBlock) {
                    $content[] = new TextBlock(self::resultLabel($block, $toolNames[$block->toolUseId] ?? null));
                    array_push($content, ...self::toolResultBlocks($block->content, $preserveAllMedia));
                } else {
                    array_push($content, ...self::inputBlocks($block, $preserveAllMedia));
                }
            }
            if ($content !== []) {
                $blocks[] = new TextBlock("\n---\n[" . $message->role->value . ']');
                array_push($blocks, ...$content);
            }
        }

        return $blocks;
    }

    /**
     * @param list<ContentBlock> $content
     * @return list<ContentBlock>
     */
    public static function toolResultBlocks(array $content, bool $preserveAllMedia = false): array
    {
        $blocks = [];
        foreach ($content as $block) {
            array_push($blocks, ...self::inputBlocks($block, $preserveAllMedia));
        }

        return $blocks;
    }

    public static function resultLabel(ToolResultBlock $block, ?string $toolName): string
    {
        $name = $toolName === null || $toolName === '' ? '' : ': ' . $toolName;
        $status = $block->status === 'error' ? ' (error)' : '';

        return '[tool result' . $name . $status . ']';
    }

    /** @return list<ContentBlock> */
    private static function inputBlocks(ContentBlock $block, bool $preserveAllMedia): array
    {
        return match (true) {
            $block instanceof TextBlock, $block instanceof ImageBlock, $block instanceof DocumentBlock => [$block],
            $block instanceof JsonBlock => [new TextBlock(self::prettyJson($block->json))],
            $block instanceof CitationsBlock => array_map(static fn (array $item): TextBlock => new TextBlock($item['text']), $block->content),
            $block instanceof GuardContentBlock => [new TextBlock($block->text['text'] ?? '[image omitted]')],
            $block instanceof SummaryBlock => [new TextBlock($block->text)],
            $block instanceof AudioBlock => [$preserveAllMedia ? $block : new TextBlock('[audio omitted]')],
            $block instanceof VideoBlock => [$preserveAllMedia ? $block : new TextBlock('[video omitted]')],
            default => [],
        };
    }

    /** Encode JSON with two spaces per indentation level. */
    public static function prettyJson(mixed $value): string
    {
        $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return Json::encode(SessionCodec::encode($value));
        }

        return preg_replace_callback(
            '/^(?: {4})+/m',
            static fn (array $match): string => str_repeat(' ', intdiv(strlen($match[0]), 2)),
            $encoded,
        ) ?? $encoded;
    }
}
