<?php

declare(strict_types=1);

namespace Strands\Conversation;

use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Models\Model;

final class SlidingWindowConversationManager implements ConversationManager
{
    private int $removedMessageCount = 0;
    private int $modelCallCount = 0;

    private ?float $compressionThreshold;

    private bool $pinFirstApplied = false;

    /** @var list<string>|null */
    private ?array $pinnedFingerprints = null;

    /**
     * @param array<string, mixed>|bool|null $proactiveCompression
     */
    public function __construct(
        private int $windowSize = 40,
        private bool $shouldTruncateResults = true,
        array|bool|null $proactiveCompression = null,
        private ?Model $tokenCountingModel = null,
        private ?int $contextWindowLimit = null,
        private ?int $pinFirst = null,
        private bool|int $perTurn = false,
    ) {
        if ($windowSize < 0) {
            throw new \InvalidArgumentException(
                "Window size must be zero or greater.",
            );
        }
        if (is_int($perTurn) && $perTurn < 1) {
            throw new \InvalidArgumentException('perTurn must be a positive frequency or a boolean.');
        }
        if ($pinFirst !== null && $pinFirst < 0) {
            throw new \InvalidArgumentException(
                "pinFirst must be zero or greater.",
            );
        }

        $this->compressionThreshold = ConversationMessageUtils::resolveCompressionThreshold(
            $proactiveCompression,
        );
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function prepareMessages(array $messages): array
    {
        $prepared = $this->withConfiguredPins(array_values($messages));
        if ($this->windowSize === 0) {
            return $this->pinnedMessages($prepared);
        }
        if (
            ConversationMessageUtils::shouldProactivelyCompress(
                $prepared,
                $this->tokenCountingModel,
                $this->contextWindowLimit,
                $this->compressionThreshold,
            )
        ) {
            $prepared = ConversationMessageUtils::trimForCompression(
                $prepared,
                $this->windowSize,
            );
        }

        return ConversationMessageUtils::trimToWindow(
            $prepared,
            $this->windowSize,
        );
    }

    /**
     * Manage the stored history before a model call when configured to do so.
     * @internal
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function beforeModelCall(array $messages, Model $model): array
    {
        if ($this->perTurn !== false) {
            $this->modelCallCount++;
        }
        if (
            ConversationMessageUtils::shouldProactivelyCompress(
                $messages,
                $this->tokenCountingModel ?? $model,
                $this->contextWindowLimit,
                $this->compressionThreshold,
            )
        ) {
            $messages = $this->reduceContext($messages);
        }

        if ($this->perTurn === true || (is_int($this->perTurn) && $this->modelCallCount % $this->perTurn === 0)) {
            return $this->applyManagement($messages);
        }

        return $messages;
    }

    /**
     * Apply the window to stored history, keeping a user message at the start of the retained conversation.
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function applyManagement(array $messages): array
    {
        if (count($messages) <= $this->windowSize) {
            return $messages;
        }
        $messages = $this->withConfiguredPins($messages);
        $trimmed = $this->windowSize === 0
            ? $this->pinnedMessages($messages)
            : $this->trimHistory($messages, count($messages) - $this->windowSize);
        $this->removedMessageCount += count($messages) - count($trimmed);

        return $trimmed;
    }

    /**
     * Reduce context after an overflow signal.
     *
     * Unlike prepareMessages(), this method is intentionally stateful and records
     * how many messages were actually removed. When an overflow is supplied,
     * large tool results are truncated before messages are dropped.
     *
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function reduceContext(
        array $messages,
        ?\Throwable $overflow = null,
    ): array {
        $messages = $this->withConfiguredPins(array_values($messages));

        if ($this->windowSize === 0) {
            $trimmed = $this->pinnedMessages($messages);
            $this->removedMessageCount += count($messages) - count($trimmed);

            return $trimmed;
        }

        if ($overflow !== null && $this->shouldTruncateResults) {
            $truncated = ConversationMessageUtils::truncateOldestToolResult(
                $messages,
            );
            if ($truncated !== null) {
                return $truncated;
            }
        }

        $trimmed = ConversationMessageUtils::trimForCompression(
            $messages,
            $this->windowSize,
        );
        if ($trimmed === $messages) {
            if ($overflow !== null) {
                throw new \RuntimeException(
                    "Unable to trim conversation context.",
                    0,
                    $overflow,
                );
            }

            return $messages;
        }

        $this->removedMessageCount += count($messages) - count($trimmed);

        return $trimmed;
    }

    public function removedMessageCount(): int
    {
        return $this->removedMessageCount;
    }

    public function shouldTruncateResults(): bool
    {
        return $this->shouldTruncateResults;
    }

    public function compressionThreshold(): ?float
    {
        return $this->compressionThreshold;
    }

    /** @return array<string, mixed> */
    public function exportState(): array
    {
        return [
            "__name__" => self::class,
            "windowSize" => $this->windowSize,
            "window_size" => $this->windowSize,
            "shouldTruncateResults" => $this->shouldTruncateResults,
            "should_truncate_results" => $this->shouldTruncateResults,
            "removedMessageCount" => $this->removedMessageCount,
            "removed_message_count" => $this->removedMessageCount,
            "perTurn" => $this->perTurn,
            "per_turn" => $this->perTurn,
            "modelCallCount" => $this->modelCallCount,
            "model_call_count" => $this->modelCallCount,
            "compressionThreshold" => $this->compressionThreshold,
            "compression_threshold" => $this->compressionThreshold,
            "contextWindowLimit" => $this->contextWindowLimit,
            "context_window_limit" => $this->contextWindowLimit,
            "pinFirst" => $this->pinFirst,
            "pin_first" => $this->pinFirst,
            "pinFirstApplied" => $this->pinFirstApplied,
            "pin_first_applied" => $this->pinFirstApplied,
            "pinnedFingerprints" => $this->pinnedFingerprints,
            "pinned_fingerprints" => $this->pinnedFingerprints,
        ];
    }

    /** @param array<string, mixed> $state */
    public function importState(array $state): void
    {
        $windowSizeValue =
            $state["windowSize"] ?? ($state["window_size"] ?? null);
        if (is_numeric($windowSizeValue)) {
            $windowSize = (int) $windowSizeValue;
            if ($windowSize >= 0) {
                $this->windowSize = $windowSize;
            }
        }

        $shouldTruncateResults =
            $state["shouldTruncateResults"] ??
            ($state["should_truncate_results"] ?? null);
        if ($shouldTruncateResults !== null) {
            $this->shouldTruncateResults = (bool) $shouldTruncateResults;
        }

        $removedMessageCount =
            $state["removedMessageCount"] ??
            ($state["removed_message_count"] ?? null);
        if (is_numeric($removedMessageCount)) {
            $this->removedMessageCount = max(0, (int) $removedMessageCount);
        }
        $perTurn = $state['perTurn'] ?? $state['per_turn'] ?? null;
        if (is_bool($perTurn) || (is_int($perTurn) && $perTurn > 0)) {
            $this->perTurn = $perTurn;
        }
        $modelCallCount = $state['modelCallCount'] ?? $state['model_call_count'] ?? 0;
        $this->modelCallCount = is_int($modelCallCount) ? max(0, $modelCallCount) : 0;

        if (
            array_key_exists("compressionThreshold", $state) ||
            array_key_exists("compression_threshold", $state)
        ) {
            $threshold =
                $state["compressionThreshold"] ??
                ($state["compression_threshold"] ?? null);
            $this->compressionThreshold = is_numeric($threshold)
                ? ConversationMessageUtils::resolveCompressionThreshold([
                    "compression_threshold" => (float) $threshold,
                ])
                : null;
        }

        if (
            array_key_exists("contextWindowLimit", $state) ||
            array_key_exists("context_window_limit", $state)
        ) {
            $contextWindowLimit =
                $state["contextWindowLimit"] ??
                ($state["context_window_limit"] ?? null);
            if (is_numeric($contextWindowLimit)) {
                $contextWindowLimit = (int) $contextWindowLimit;
                $this->contextWindowLimit =
                    $contextWindowLimit > 0 ? $contextWindowLimit : null;
            }
        }

        $pinFirst = $state["pinFirst"] ?? ($state["pin_first"] ?? null);
        if (is_numeric($pinFirst)) {
            $this->pinFirst = max(0, (int) $pinFirst);
        }
        $applied = $state["pinFirstApplied"] ?? ($state["pin_first_applied"] ?? null);
        if (is_bool($applied)) {
            $this->pinFirstApplied = $applied;
        }
        $fingerprints = $state["pinnedFingerprints"] ?? ($state["pinned_fingerprints"] ?? null);
        if (is_array($fingerprints)) {
            $this->pinnedFingerprints = array_values(array_filter(
                $fingerprints,
                static fn(mixed $fingerprint): bool => is_string($fingerprint),
            ));
        } elseif ($this->pinFirstApplied) {
            $this->pinnedFingerprints = [];
        }
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    private function trimHistory(array $messages, int $start): array
    {
        $anchor = null;
        foreach ($messages as $index => $message) {
            if (
                $message->role === Role::User && !ConversationMessageUtils::hasToolResult($message)
                && !ConversationMessageUtils::hasToolUse($message)
            ) {
                if ($index >= $start) {
                    return ConversationMessageUtils::trimFromIndex($messages, $index) ?? $messages;
                }
                $anchor = $index;
            }
        }

        if ($anchor !== null) {
            for ($index = $start; $index + 1 < count($messages); $index++) {
                if (
                    ConversationMessageUtils::hasToolUse($messages[$index])
                    && ConversationMessageUtils::hasToolResult($messages[$index + 1])
                ) {
                    $prefix = $this->pinnedMessages($messages, before: $index, anchor: $anchor);

                    return [...$prefix, ...array_slice($messages, $index)];
                }
            }
        }

        return $messages;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    private function pinnedMessages(array $messages, ?int $before = null, ?int $anchor = null): array
    {
        $retained = [];
        $end = $before ?? count($messages);
        for ($index = 0; $index < $end; $index++) {
            if ($index === $anchor || MessagePinning::isPinned($messages, $index)) {
                $retained[] = $messages[$index];
            }
        }

        return $retained;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    private function withConfiguredPins(array $messages): array
    {
        if ($this->pinFirst === null || $this->pinFirst < 1) {
            return $messages;
        }

        [$messages, $this->pinnedFingerprints] = MessagePinning::applyPinFirstOnce(
            $messages,
            $this->pinnedFingerprints,
            $this->pinFirst,
        );
        $this->pinFirstApplied = true;

        return $messages;
    }
}
