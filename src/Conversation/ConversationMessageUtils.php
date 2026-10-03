<?php

declare(strict_types=1);

namespace Strands\Conversation;

use Strands\Messages\ContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Support\Json;

final class ConversationMessageUtils
{
    public const DEFAULT_COMPRESSION_THRESHOLD = 0.7;
    public const DEFAULT_CONTEXT_WINDOW_LIMIT = 200_000;
    public const DEFAULT_TOOL_RESULT_PRESERVE_CHARS = 200;

    private const TRUNCATION_MARKER = "... [truncated:";

    private function __construct()
    {
    }

    /** @param array<string, mixed>|bool|null $proactiveCompression */
    public static function resolveCompressionThreshold(
        array|bool|null $proactiveCompression,
    ): ?float {
        if ($proactiveCompression === true) {
            $threshold = self::DEFAULT_COMPRESSION_THRESHOLD;
        } elseif (is_array($proactiveCompression)) {
            $rawThreshold =
                $proactiveCompression["compression_threshold"] ??
                ($proactiveCompression["compressionThreshold"] ??
                    self::DEFAULT_COMPRESSION_THRESHOLD);
            if (!is_numeric($rawThreshold)) {
                throw new \InvalidArgumentException(
                    "compression_threshold must be numeric.",
                );
            }
            $threshold = (float) $rawThreshold;
        } else {
            return null;
        }

        if ($threshold <= 0.0 || $threshold > 1.0) {
            throw new \InvalidArgumentException(
                sprintf(
                    "compression_threshold must be between 0 (exclusive) and 1 (inclusive), got %s.",
                    (string) $threshold,
                ),
            );
        }

        return $threshold;
    }

    /**
     * @param list<Message> $messages
     */
    public static function shouldProactivelyCompress(
        array $messages,
        ?Model $model,
        ?int $contextWindowLimit,
        ?float $compressionThreshold,
    ): bool {
        if ($compressionThreshold === null) {
            return false;
        }

        $limit = self::resolveContextWindowLimit($model, $contextWindowLimit);
        if ($limit < 1) {
            return false;
        }

        $tokens = self::countTokens($messages, $model);

        return $tokens / $limit >= $compressionThreshold;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function trimToWindow(array $messages, int $windowSize): array
    {
        if ($windowSize < 1 || count($messages) <= $windowSize) {
            return $messages;
        }

        $trimIndex = count($messages) - $windowSize;

        return self::trimFromIndex($messages, $trimIndex) ?? $messages;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function trimForCompression(
        array $messages,
        int $windowSize,
    ): array {
        $count = count($messages);
        if ($count <= 2) {
            return array_values($messages);
        }

        $trimIndex = $count <= $windowSize ? 2 : $count - $windowSize;
        if ($trimIndex < 1 || $trimIndex >= $count) {
            return array_values($messages);
        }

        return self::trimFromIndex($messages, $trimIndex) ?? $messages;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>|null
     */
    public static function trimFromIndex(
        array $messages,
        int $trimIndex,
    ): ?array {
        if ($trimIndex <= 0) {
            return array_values($messages);
        }

        $validTrimIndex = self::findValidTrimIndex($messages, $trimIndex);
        if ($validTrimIndex === null) {
            return null;
        }

        $retained = [];
        foreach ($messages as $index => $message) {
            if (
                $index >= $validTrimIndex ||
                MessagePinning::isPinned($messages, $index)
            ) {
                $retained[] = $message;
            }
        }

        return $retained;
    }

    /**
     * @param list<Message> $messages
     */
    public static function findValidTrimIndex(
        array $messages,
        int $trimIndex,
    ): ?int {
        $count = count($messages);
        if ($trimIndex <= 0) {
            return 0;
        }

        if ($trimIndex >= $count) {
            return null;
        }

        if (
            self::hasToolResult($messages[$trimIndex]) &&
            self::hasToolUse($messages[$trimIndex - 1])
        ) {
            return $trimIndex - 1;
        }

        while ($trimIndex < $count) {
            $message = $messages[$trimIndex];
            if (self::hasToolResult($message)) {
                $trimIndex++;
                continue;
            }

            if (
                self::hasToolUse($message) &&
                !self::nextMessageHasToolResult($messages, $trimIndex)
            ) {
                $trimIndex++;
                continue;
            }

            return $trimIndex;
        }

        return null;
    }

    /**
     * @param list<Message> $messages
     */
    public static function adjustSplitPointForToolPairs(
        array $messages,
        int $splitPoint,
    ): ?int {
        $count = count($messages);
        if ($splitPoint < 0 || $splitPoint > $count) {
            return null;
        }

        if ($splitPoint === 0 || $splitPoint === $count) {
            return $splitPoint;
        }

        if (
            self::hasToolResult($messages[$splitPoint]) &&
            self::hasToolUse($messages[$splitPoint - 1])
        ) {
            return $splitPoint - 1;
        }

        while ($splitPoint < $count) {
            $message = $messages[$splitPoint];
            if (
                self::hasToolResult($message) ||
                (self::hasToolUse($message) &&
                    !self::nextMessageHasToolResult($messages, $splitPoint))
            ) {
                $splitPoint++;
                continue;
            }

            return $splitPoint;
        }

        return null;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>|null
     */
    public static function truncateOldestToolResult(
        array $messages,
        int $preserveChars = self::DEFAULT_TOOL_RESULT_PRESERVE_CHARS,
    ): ?array {
        foreach ($messages as $messageIndex => $message) {
            if (
                !self::hasToolResult($message) ||
                MessagePinning::isPinned($messages, $messageIndex)
            ) {
                continue;
            }

            $replacement = self::truncateToolResultsInMessage(
                $message,
                $preserveChars,
            );
            if (!$replacement instanceof Message) {
                continue;
            }

            $updated = array_values($messages);
            $updated[$messageIndex] = $replacement;

            return array_values($updated);
        }

        return null;
    }

    public static function hasToolResult(Message $message): bool
    {
        foreach ($message->content as $block) {
            if ($block instanceof ToolResultBlock) {
                return true;
            }
        }

        return false;
    }

    public static function hasToolUse(Message $message): bool
    {
        foreach ($message->content as $block) {
            if ($block instanceof ToolUseBlock) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Message> $messages
     */
    public static function messagesToSummaryText(array $messages): string
    {
        $lines = [];
        foreach ($messages as $message) {
            $lines[] = sprintf(
                "%s: %s",
                $message->role->value,
                self::messageContentToText($message),
            );
        }

        return trim(implode("\n", $lines));
    }

    private static function truncateToolResultsInMessage(
        Message $message,
        int $preserveChars,
    ): ?Message {
        $changed = false;
        $content = [];
        foreach ($message->content as $block) {
            if (!$block instanceof ToolResultBlock) {
                $content[] = $block;
                continue;
            }

            $replacementContent = [];
            $toolResultChanged = false;
            foreach ($block->content as $toolResultContent) {
                $replacementBlock = self::truncateToolResultContent(
                    $toolResultContent,
                    $preserveChars,
                );
                if ($replacementBlock !== $toolResultContent) {
                    $toolResultChanged = true;
                }

                $replacementContent[] = $replacementBlock;
            }

            if ($toolResultChanged) {
                $changed = true;
                $content[] = new ToolResultBlock(
                    toolUseId: $block->toolUseId,
                    status: $block->status,
                    content: $replacementContent,
                    error: $block->error,
                );
                continue;
            }

            $content[] = $block;
        }

        if (!$changed) {
            return null;
        }

        return new Message($message->role, $content, $message->metadata, $message->trackingId);
    }

    private static function truncateToolResultContent(
        ContentBlock $block,
        int $preserveChars,
    ): ContentBlock {
        if ($block instanceof ImageBlock) {
            return new TextBlock(self::imagePlaceholder($block));
        }

        if (!$block instanceof TextBlock) {
            return $block;
        }

        $text = $block->text;
        if (
            str_contains($text, self::TRUNCATION_MARKER) ||
            strlen($text) <= 2 * $preserveChars
        ) {
            return $block;
        }

        $prefix = substr($text, 0, $preserveChars);
        $suffix = substr($text, -$preserveChars);
        $removed = strlen($text) - 2 * $preserveChars;

        return new TextBlock(
            sprintf(
                "%s...\n\n... [truncated: %d chars removed] ...\n\n...%s",
                $prefix,
                $removed,
                $suffix,
            ),
        );
    }

    private static function imagePlaceholder(ImageBlock $block): string
    {
        $bytes = $block->source["bytes"] ?? "";
        $byteCount = is_string($bytes) ? strlen($bytes) : 0;

        return sprintf("[image: %s, %d bytes]", $block->format, $byteCount);
    }

    /**
     * @param list<Message> $messages
     */
    private static function nextMessageHasToolResult(
        array $messages,
        int $index,
    ): bool {
        return isset($messages[$index + 1]) &&
            self::hasToolResult($messages[$index + 1]);
    }

    /**
     * @param list<Message> $messages
     */
    private static function countTokens(array $messages, ?Model $model): int
    {
        if ($model instanceof Model) {
            try {
                return max(0, $model->countTokens($messages));
            } catch (\Throwable) {
                // Fall back to the lightweight estimator below.
            }
        }

        $total = 0;
        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                $total += self::estimateBlockTokens($block);
            }
        }

        return $total;
    }

    private static function resolveContextWindowLimit(
        ?Model $model,
        ?int $contextWindowLimit,
    ): int {
        if ($contextWindowLimit !== null && $contextWindowLimit > 0) {
            return $contextWindowLimit;
        }

        $config = $model?->getConfig() ?? [];
        foreach (
            [
                "contextWindowLimit",
                "context_window_limit",
                "maxContextTokens",
                "max_context_tokens",
            ] as $key
        ) {
            $value = $config[$key] ?? null;
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return self::DEFAULT_CONTEXT_WINDOW_LIMIT;
    }

    private static function estimateBlockTokens(ContentBlock $block): int
    {
        if ($block instanceof TextBlock) {
            return (int) ceil(strlen($block->text) / 4);
        }

        if ($block instanceof ToolUseBlock) {
            return (int) ceil(
                (strlen($block->name) + strlen(Json::encode($block->input))) /
                    2,
            );
        }

        if ($block instanceof ToolResultBlock) {
            $total = 0;
            foreach ($block->content as $item) {
                $total += self::estimateBlockTokens($item);
            }

            return $total;
        }

        if ($block instanceof JsonBlock) {
            return (int) ceil(strlen(Json::encode($block->json)) / 2);
        }

        return (int) ceil(strlen(Json::encode($block->toArray())) / 4);
    }

    private static function messageContentToText(Message $message): string
    {
        $parts = [];
        foreach ($message->content as $block) {
            $parts[] = self::blockToText($block);
        }

        return trim(
            implode(
                " ",
                array_filter(
                    $parts,
                    static fn(string $part): bool => $part !== "",
                ),
            ),
        );
    }

    private static function blockToText(ContentBlock $block): string
    {
        if ($block instanceof TextBlock) {
            return $block->text;
        }

        if ($block instanceof ToolUseBlock) {
            return sprintf(
                "tool use %s (%s): %s",
                $block->name,
                $block->toolUseId,
                Json::encode($block->input),
            );
        }

        if ($block instanceof ToolResultBlock) {
            $items = [];
            foreach ($block->content as $item) {
                $items[] = self::blockToText($item);
            }

            return sprintf(
                "tool result %s (%s): %s",
                $block->toolUseId,
                $block->status,
                trim(implode(" ", $items)),
            );
        }

        if ($block instanceof ImageBlock) {
            return self::imagePlaceholder($block);
        }

        return Json::encode($block->toArray());
    }
}
