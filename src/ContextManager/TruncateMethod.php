<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Session\SessionCodec;
use Strands\Support\Json;

/**
 * Truncate reduction method.
 *
 * Replaces content with a preview (head, tail, or head-tail).
 */
final class TruncateMethod
{
    public const DEFAULT_PREVIEW_TOKENS = 1000;

    public const CHARS_PER_TOKEN = 4;

    /**
     * Build a head/tail preview of the text, or return the original if within budget.
     */
    public static function buildPreview(
        string $fullText,
        int $blockCount,
        ?TruncateConfig $config = null,
    ): string {
        $config ??= new TruncateConfig();
        $previewTokens = max(0, min($config->previewTokens, intdiv(PHP_INT_MAX, self::CHARS_PER_TOKEN)));
        $previewChars = $previewTokens * self::CHARS_PER_TOKEN;
        $totalChars = mb_strlen($fullText, 'UTF-8');

        if ($totalChars <= $previewChars) {
            return $fullText;
        }

        $headChars = (int) ($previewChars * $config->preview->headShare());
        $tailChars = $previewChars - $headChars;
        $head = mb_substr($fullText, 0, $headChars, 'UTF-8');
        $tail = $tailChars > 0 ? mb_substr($fullText, -$tailChars, null, 'UTF-8') : '';
        $elided = $totalChars - $headChars - $tailChars;
        $marker = sprintf('[... %s chars elided ...]', number_format($elided));
        $preview = implode("\n\n", array_values(array_filter(
            [$head, $marker, $tail],
            static fn (string $part): bool => $part !== '',
        )));
        $blocksWord = $blockCount === 1 ? 'block' : 'blocks';
        $approxTokens = number_format((int) ceil($totalChars / self::CHARS_PER_TOKEN));
        $result = sprintf(
            '[Truncated: %d %s, ~%s tokens]',
            $blockCount,
            $blocksWord,
            $approxTokens,
        ) . "\n\n" . $preview;

        if (mb_strlen($result, 'UTF-8') >= $totalChars) {
            return $fullText;
        }

        return $result;
    }

    /**
     * Truncate textual content in a ToolResult, preserving opaque blocks.
     */
    public static function truncateToolResult(ToolResultBlock $block, ?TruncateConfig $config = null): ToolResultBlock
    {
        $preview = self::previewToolResult($block, $config);

        return $preview === null ? $block : new ToolResultBlock(
            $block->toolUseId,
            $block->status,
            [new TextBlock($preview['preview']), ...$preview['kept']],
            $block->error,
        );
    }

    /** @return array{preview: string, kept: list<ContentBlock>}|null */
    public static function previewToolResult(ToolResultBlock $block, ?TruncateConfig $config = null): ?array
    {
        $textual = [];
        $opaque = [];

        foreach ($block->content as $item) {
            if ($item instanceof TextBlock && !$item instanceof OffloadedBlock) {
                $textual[] = $item->text;
            } elseif ($item instanceof JsonBlock) {
                $textual[] = self::prettyJson($item->json);
            } else {
                $opaque[] = $item;
            }
        }

        if ($textual === []) {
            return null;
        }

        $fullText = implode("\n", $textual);
        $preview = self::buildPreview($fullText, count($textual), $config);
        return $preview === $fullText ? null : ['preview' => $preview, 'kept' => $opaque];
    }

    /**
     * Truncate a text ContentBlock, or return the original if within budget.
     */
    public static function truncateTextBlock(TextBlock $block, ?TruncateConfig $config = null): ContentBlock
    {
        $preview = self::buildPreview($block->text, 1, $config);
        if ($preview === $block->text) {
            return $block;
        }

        return new TextBlock($preview);
    }

    /**
     * Render a JSON payload with two-space indentation and unescaped
     * slashes/unicode. JSON_PRETTY_PRINT indents four spaces; collapse the
     * leading indentation groups to match the two-space layout.
     */
    private static function prettyJson(mixed $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        if ($encoded === false) {
            // Non-UTF8 payloads stay renderable once byte-safe encoded.
            $encoded = Json::encode(SessionCodec::encode($value));
        }

        $collapsed = preg_replace_callback(
            '/^(?: {4})+/m',
            static fn (array $match): string => str_repeat(' ', intdiv(strlen((string) $match[0]), 2)),
            $encoded,
        );

        return $collapsed ?? $encoded;
    }
}
