<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Messages\AudioBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\VideoBlock;

/** @internal */
final class OffloadPlaceholder
{
    public const string EARLIER_MESSAGES = 'earlier messages';

    private const string REMOVED_MEDIA = 'removed from context after it was received';

    /** @param 'drop'|'truncate'|'summarize' $method */
    public static function create(string $method, string $preview, ?string $reference, int $tokens): OffloadedBlock
    {
        return new OffloadedBlock(
            $preview . ($reference === null ? '' : ' [ref: ' . $reference . ']'),
            $method,
            ref: $reference,
            tokens: $tokens > 0 ? $tokens : null,
        );
    }

    /** @param list<ContentBlock> $blocks */
    public static function carriedTokens(array $blocks): int
    {
        $total = 0;
        foreach ($blocks as $block) {
            foreach ($block instanceof ToolResultBlock ? $block->content : [$block] as $item) {
                if ($item instanceof OffloadedBlock) {
                    $total += $item->tokens ?? 0;
                }
            }
        }

        return $total;
    }

    public static function mediaKind(ContentBlock $block): ?string
    {
        return match (true) {
            $block instanceof ImageBlock => 'image',
            $block instanceof DocumentBlock => 'document',
            $block instanceof AudioBlock => 'audio',
            $block instanceof VideoBlock => 'video',
            default => null,
        };
    }

    public static function dropped(int $tokens, ?string $media = null): string
    {
        return self::marker('Dropped', $media, self::tokenLabel($tokens), $media === null ? null : self::REMOVED_MEDIA);
    }

    public static function droppedMessages(int $tokens): string
    {
        return self::marker('Dropped', self::EARLIER_MESSAGES, self::tokenLabel($tokens));
    }

    public static function offloaded(int $tokens, ?string $media): string
    {
        return self::marker('Offloaded', $media, self::tokenLabel($tokens), $media === null ? null : self::REMOVED_MEDIA);
    }

    public static function elided(int $tokens): string
    {
        $size = self::tokenLabel($tokens);

        return '[... ' . self::EARLIER_MESSAGES . ' elided' . ($size === null ? '' : ', ' . $size) . ' ...]';
    }

    public static function summarized(string $description, int $tokens, ?string $summary): string
    {
        $header = self::marker('Summarized', $description, self::tokenLabel($tokens));

        return $summary !== null && $summary !== '' ? $header . "\n\n" . $summary : $header;
    }

    private static function marker(string $label, ?string ...$details): string
    {
        $shown = array_filter($details, static fn (?string $value): bool => $value !== null && $value !== '');

        return $shown === [] ? '[' . $label . ']' : '[' . $label . ': ' . implode(', ', $shown) . ']';
    }

    private static function tokenLabel(int $tokens): ?string
    {
        return $tokens > 0 ? '~' . number_format($tokens) . ' tokens' : null;
    }
}
