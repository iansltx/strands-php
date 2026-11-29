<?php

declare(strict_types=1);

namespace Strands\Conversation;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\StreamOptions;

final class SummarizingConversationManager implements ConversationManager
{
    private const DEFAULT_SUMMARIZATION_PROMPT = <<<'PROMPT'
    You are a conversation summarizer. Provide a concise summary of the conversation history.

    Format Requirements:
    - You MUST create a structured and concise summary in bullet-point format.
    - You MUST NOT respond conversationally.
    - You MUST NOT address the user directly.
    - You MUST NOT comment on tool availability.

    Assumptions:
    - You MUST NOT assume tool executions failed unless otherwise stated.

    Task:
    Your task is to create a structured summary document:
    - It MUST contain bullet points with key topics and questions covered
    - It MUST contain bullet points for all significant tools executed and their results
    - It MUST contain bullet points for any code or technical information shared
    - It MUST contain a section of key insights gained
    - It MUST format the summary in the third person
    PROMPT;

    private ?string $summary = null;

    private ?Message $summaryMessage = null;

    private int $removedMessageCount = 0;

    private ?float $compressionThreshold;

    private bool $pinFirstApplied = false;

    /** @var list<string>|null */
    private ?array $pinnedFingerprints = null;

    /**
     * @param array<string, mixed>|bool|null $proactiveCompression
     */
    public function __construct(
        private int $windowSize = 20,
        private ?Model $summarizationModel = null,
        private ?string $summarizationSystemPrompt = null,
        array|bool|null $proactiveCompression = null,
        private ?Model $tokenCountingModel = null,
        private ?int $contextWindowLimit = null,
        private ?int $pinFirst = null,
    ) {
        if ($windowSize < 1) {
            throw new \InvalidArgumentException(
                "Window size must be at least 1.",
            );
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
        $messages = array_values($messages);
        $shouldSummarize =
            count($messages) > $this->windowSize ||
            ConversationMessageUtils::shouldProactivelyCompress(
                $messages,
                $this->tokenCountingModel ?? $this->summarizationModel,
                $this->contextWindowLimit,
                $this->compressionThreshold,
            );

        if (!$shouldSummarize) {
            return $this->withSummaryMessage($messages);
        }

        try {
            return $this->summarizeOldest($messages, recordRemoval: false);
        } catch (\Throwable) {
            return $this->withSummaryMessage($messages);
        }
    }

    /**
     * Reduce context after an overflow signal by replacing older messages with a
     * summary. Summarization errors are rethrown for reactive overflow recovery.
     *
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function reduceContext(
        array $messages,
        ?\Throwable $overflow = null,
    ): array {
        try {
            return $this->summarizeOldest(
                array_values($messages),
                recordRemoval: true,
            );
        } catch (\Throwable $exception) {
            if ($overflow !== null) {
                throw new \RuntimeException(
                    "Unable to summarize conversation context.",
                    0,
                    $exception,
                );
            }

            return array_values($messages);
        }
    }

    public function summary(): ?string
    {
        return $this->summary;
    }

    public function summaryMessage(): ?Message
    {
        return $this->summaryMessage;
    }

    public function removedMessageCount(): int
    {
        return $this->removedMessageCount;
    }

    public function compressionThreshold(): ?float
    {
        return $this->compressionThreshold;
    }

    /** @return array<string, mixed> */
    public function exportState(): array
    {
        $summaryMessage = $this->summaryMessage?->toArray();

        return [
            "__name__" => self::class,
            "windowSize" => $this->windowSize,
            "window_size" => $this->windowSize,
            "summary" => $this->summary,
            "summaryMessage" => $summaryMessage,
            "summary_message" => $summaryMessage,
            "removedMessageCount" => $this->removedMessageCount,
            "removed_message_count" => $this->removedMessageCount,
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
            if ($windowSize >= 1) {
                $this->windowSize = $windowSize;
            }
        }

        $this->summary = isset($state["summary"])
            ? (string) $state["summary"]
            : null;

        $summaryMessage =
            $state["summaryMessage"] ?? ($state["summary_message"] ?? null);
        if (is_array($summaryMessage)) {
            /** @var array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} $message */
            $message = $summaryMessage;
            $this->summaryMessage = Message::fromSavedArray($message);
        } elseif ($this->summary !== null) {
            $this->summaryMessage = $this->messageFromSummaryText(
                $this->summary,
            );
        } else {
            $this->summaryMessage = null;
        }

        $removedMessageCount =
            $state["removedMessageCount"] ??
            ($state["removed_message_count"] ?? null);
        if (is_numeric($removedMessageCount)) {
            $this->removedMessageCount = max(0, (int) $removedMessageCount);
        }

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
    private function summarizeOldest(
        array $messages,
        bool $recordRemoval,
    ): array {
        $splitPoint = $this->splitPoint($messages);
        if ($splitPoint <= 0) {
            throw new \RuntimeException(
                "Cannot summarize: insufficient messages for summarization.",
            );
        }

        $messages = $this->withConfiguredPins($messages);
        [$protected, $messagesToSummarize] = MessagePinning::partition(
            $messages,
            0,
            $splitPoint,
        );
        if ($messagesToSummarize === []) {
            throw new \RuntimeException(
                "Cannot summarize: all messages in the summarize range are pinned.",
            );
        }
        $remainingMessages = array_values(array_slice($messages, $splitPoint));

        if ($recordRemoval) {
            $removed = count($messagesToSummarize);
            if ($this->summaryMessage instanceof Message) {
                $removed = max(0, $removed - 1);
            }
            $this->removedMessageCount += $removed;
        }

        $this->summaryMessage = $this->generateSummary($messagesToSummarize);
        $this->summary = $this->summaryTextFromMessage($this->summaryMessage);

        return array_values(
            array_merge($protected, [$this->summaryMessage], $remainingMessages),
        );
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

    /**
     * @param list<Message> $messages
     */
    private function splitPoint(array $messages): int
    {
        $count = count($messages);
        if ($count <= 1) {
            return 0;
        }

        $splitPoint =
            $count > $this->windowSize ? $count - $this->windowSize : 1;

        $adjusted = ConversationMessageUtils::adjustSplitPointForToolPairs(
            $messages,
            $splitPoint,
        );
        if ($adjusted === null || $adjusted >= $count) {
            return 0;
        }

        return $adjusted;
    }

    /**
     * @param list<Message> $messages
     */
    private function generateSummary(array $messages): Message
    {
        if ($this->summarizationModel instanceof Model) {
            return $this->generateSummaryWithModel($messages);
        }

        return $this->messageFromSummaryText(
            ConversationMessageUtils::messagesToSummaryText($messages),
        );
    }

    /**
     * @param list<Message> $messages
     */
    private function generateSummaryWithModel(array $messages): Message
    {
        $model = $this->summarizationModel;
        if (!$model instanceof Model) {
            throw new \LogicException("Summarization model is not configured.");
        }

        $summarizationMessages = array_values(
            array_merge($messages, [
                Message::user("Please summarize this conversation."),
            ]),
        );

        $aggregator = $model->streamAggregated(
            $summarizationMessages,
            new StreamOptions(
                systemPrompt: $this->summarizationSystemPrompt ??
                    self::DEFAULT_SUMMARIZATION_PROMPT,
            ),
        );

        foreach ($aggregator as $_) {
        }

        $result = $aggregator->getReturn();
        $summary = trim($result->message->text());
        if ($summary === "") {
            $summary = ConversationMessageUtils::messagesToSummaryText(
                $messages,
            );
        }

        return $this->messageFromSummaryText($summary);
    }

    private function messageFromSummaryText(string $summary): Message
    {
        return Message::user("Conversation summary so far: " . $summary);
    }

    private function summaryTextFromMessage(Message $message): string
    {
        return preg_replace(
            "/^Conversation summary so far:\s*/",
            "",
            $message->text(),
        ) ?? $message->text();
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    private function withSummaryMessage(array $messages): array
    {
        if ($this->summaryMessage === null) {
            return $messages;
        }

        $firstMessage = $messages[0] ?? null;
        if (
            $firstMessage instanceof Message &&
            $firstMessage->toArray() === $this->summaryMessage->toArray()
        ) {
            return $messages;
        }

        return array_values(array_merge([$this->summaryMessage], $messages));
    }
}
