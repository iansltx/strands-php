<?php

declare(strict_types=1);

namespace Strands\Conversation;

use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

final class MessagePinning
{
    private function __construct()
    {
    }

    /**
     * @param list<Message> $messages
     */
    public static function isPinned(array $messages, int $index): bool
    {
        if (!isset($messages[$index])) {
            return false;
        }
        if (self::hasPinnedFlag($messages[$index])) {
            return true;
        }

        $ids = self::toolUseIds($messages[$index]);
        if ($ids === []) {
            return false;
        }

        foreach ([$index - 1, $index + 1] as $neighbor) {
            if (!isset($messages[$neighbor])) {
                continue;
            }
            if (
                self::hasPinnedFlag($messages[$neighbor]) &&
                array_intersect($ids, self::toolUseIds($messages[$neighbor])) !== []
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function pin(array $messages, int $index): array
    {
        $messages[$index] = self::withPinnedFlag($messages[$index], true);

        return array_values($messages);
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function unpin(array $messages, int $index): array
    {
        $messages[$index] = self::withPinnedFlag($messages[$index], false);

        return array_values($messages);
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function applyPinFirst(array $messages, int $count): array
    {
        $limit = min(max(0, $count), count($messages));
        for ($index = 0; $index < $limit; $index++) {
            $messages = self::pin($messages, $index);
        }

        return $messages;
    }

    /**
     * Pin the first messages once, then reapply those same pins on later lists.
     *
     * @param list<Message> $messages
     * @param list<string>|null $fingerprints
     * @return array{0: list<Message>, 1: list<string>}
     */
    public static function applyPinFirstOnce(
        array $messages,
        ?array $fingerprints,
        int $count,
    ): array {
        if ($fingerprints === null) {
            $limit = min(max(0, $count), count($messages));
            $fingerprints = [];
            for ($index = 0; $index < $limit; $index++) {
                $fingerprints[] = self::fingerprint($messages[$index]);
                $messages = self::pin($messages, $index);
            }

            return [$messages, $fingerprints];
        }

        $remaining = $fingerprints;
        foreach ($messages as $index => $message) {
            $match = array_search(
                self::fingerprint($message),
                $remaining,
                true,
            );
            if ($match === false) {
                continue;
            }
            unset($remaining[$match]);
            if (!self::hasPinnedFlag($message)) {
                $messages = self::pin($messages, $index);
            }
        }

        return [$messages, $fingerprints];
    }

    /**
     * @param list<Message> $messages
     * @return array{0: list<Message>, 1: list<Message>}
     */
    public static function partition(
        array $messages,
        int $start,
        int $end,
    ): array {
        $pinned = [];
        $unpinned = [];
        for ($index = $start; $index < $end; $index++) {
            if (!isset($messages[$index])) {
                continue;
            }
            if (self::isPinned($messages, $index)) {
                $pinned[] = $messages[$index];
                continue;
            }
            $unpinned[] = $messages[$index];
        }

        return [$pinned, $unpinned];
    }

    public static function fingerprint(Message $message): string
    {
        if (
            is_string($message->trackingId) &&
            $message->trackingId !== ""
        ) {
            return "id:" . $message->trackingId;
        }

        $toolIds = self::toolUseIds($message);
        sort($toolIds);

        return "content:" . hash(
            "sha256",
            $message->role->value . "\n" . $message->text() . "\n" . implode(",", $toolIds),
        );
    }

    public static function hasPinnedFlag(Message $message): bool
    {
        $custom = $message->metadata["custom"] ?? null;

        return is_array($custom) && ($custom["pinned"] ?? null) === true;
    }

    private static function withPinnedFlag(Message $message, bool $pinned): Message
    {
        $metadata = $message->metadata ?? [];
        $custom = $metadata["custom"] ?? null;
        $custom = is_array($custom) ? $custom : [];
        if ($pinned) {
            $custom["pinned"] = true;
            $metadata["custom"] = $custom;

            return $message->withMetadata($metadata);
        }

        unset($custom["pinned"]);
        if ($custom === []) {
            unset($metadata["custom"]);
        } else {
            $metadata["custom"] = $custom;
        }

        return $message->withMetadata($metadata === [] ? null : $metadata);
    }

    /** @return list<string> */
    private static function toolUseIds(Message $message): array
    {
        $ids = [];
        foreach ($message->content as $block) {
            if (
                ($block instanceof ToolUseBlock || $block instanceof ToolResultBlock) &&
                $block->toolUseId !== ""
            ) {
                $ids[] = $block->toolUseId;
            }
        }

        return $ids;
    }
}
