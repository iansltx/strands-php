<?php

declare(strict_types=1);

namespace Strands\Conversation;

use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;

/** @internal Last-resort reduction after a conversation or its summarizer overflows. */
final class ConversationOverflowTruncator
{
    private const int PRESERVE_CHARS = 2000;

    /**
     * @param list<Message> $messages
     * @return list<Message>|null
     */
    public static function truncate(array $messages, int $budget): ?array
    {
        $candidates = [];
        foreach ($messages as $messageIndex => $message) {
            if (MessagePinning::isPinned($messages, $messageIndex)) {
                continue;
            }
            foreach (self::textBlocks($message) as [$blockIndex, $itemIndex, $text]) {
                if (strlen($text) <= self::PRESERVE_CHARS || preg_match('/\.\.\. \[truncated: \d+ chars removed\] \.\.\./', $text) === 1) {
                    continue;
                }
                $length = preg_match_all('/./su', $text);
                if ($length !== false && $length > self::PRESERVE_CHARS) {
                    $candidates[] = [$messageIndex, $blockIndex, $itemIndex, $text, $length];
                }
            }
        }
        if ($candidates === []) {
            return null;
        }
        usort($candidates, static fn (array $left, array $right): int => $right[4] <=> $left[4]);
        $replacements = [];
        foreach (array_slice($candidates, 0, $budget) as [$messageIndex, $blockIndex, $itemIndex, $text, $length]) {
            $replacements[$messageIndex][$blockIndex][$itemIndex] = new TextBlock(self::preview($text, $length));
        }
        foreach ($replacements as $messageIndex => $blocks) {
            $message = $messages[$messageIndex];
            $content = $message->content;
            foreach ($blocks as $blockIndex => $items) {
                $block = $content[$blockIndex];
                if ($block instanceof ToolResultBlock) {
                    $content[$blockIndex] = new ToolResultBlock(
                        $block->toolUseId,
                        $block->status,
                        array_values(array_replace($block->content, $items)),
                        $block->error,
                    );
                } else {
                    $content[$blockIndex] = $items[-1];
                }
            }
            $messages[$messageIndex] = new Message($message->role, array_values($content), $message->metadata, $message->trackingId);
        }

        return array_values($messages);
    }

    /** @return iterable<array{int, int, string}> */
    private static function textBlocks(Message $message): iterable
    {
        foreach ($message->content as $blockIndex => $block) {
            if ($block instanceof TextBlock) {
                yield [$blockIndex, -1, $block->text];
            } elseif ($block instanceof ToolResultBlock) {
                foreach ($block->content as $itemIndex => $item) {
                    if ($item instanceof TextBlock) {
                        yield [$blockIndex, $itemIndex, $item->text];
                    }
                }
            }
        }
    }

    private static function preview(string $text, int $length): string
    {
        $keep = min(self::PRESERVE_CHARS, intdiv($length, 4));
        preg_match('/\A.{' . $keep . '}/su', $text, $head);
        // Keep the reverse search bounded and discard any partial UTF-8 character at the boundary.
        $tailWindow = preg_replace('/\A[\x80-\xBF]+/', '', substr($text, -4 * $keep)) ?? '';
        preg_match('/.{' . $keep . '}\z/su', $tailWindow, $tail);
        $removed = $length - 2 * $keep;

        return ($head[0] ?? '') . "...\n\n... [truncated: {$removed} chars removed] ...\n\n..." . ($tail[0] ?? '');
    }
}
