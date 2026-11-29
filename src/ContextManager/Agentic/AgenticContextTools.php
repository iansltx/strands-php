<?php

declare(strict_types=1);

namespace Strands\ContextManager\Agentic;

use Strands\Conversation\ConversationMessageUtils;
use Strands\Conversation\MessagePinning;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;

/**
 * Model-driven conversation compression: the three tools injected when an agent
 * is created with context_manager="agentic" (summarize_context, truncate_context,
 * pin_context). The model calls them to manage its own conversation history.
 *
 * Ports upstream `_context_manager/modes/agentic/agentic_context.py`.
 */
final class AgenticContextTools
{
    // Default number of recent messages to preserve verbatim during summarization or truncation.
    private const DEFAULT_KEEP_RECENT_MESSAGES = 10;

    // Default fraction of the oldest messages to fold into the summary.
    private const DEFAULT_SUMMARY_RATIO = 0.3;

    // Minimum allowed summary ratio (prevents near-zero compression).
    private const MIN_SUMMARY_RATIO = 0.1;

    // Maximum allowed summary ratio (prevents summarizing nearly everything).
    private const MAX_SUMMARY_RATIO = 0.8;

    // Minimum conversation length required before any compression operation can run.
    private const MIN_MESSAGES_FOR_COMPRESSION = 2;

    private const SUMMARIZE_DESCRIPTION = <<<'DESC'
    Compress the oldest messages in your conversation into a concise summary to free up context space.

    The summary preserves key information while reducing token usage. Recent messages are kept
    verbatim. Pinned messages are never summarized away. Often most useful with message_type
    "messages" to preserve tool results verbatim while condensing discussion.
    DESC;

    private const TRUNCATE_DESCRIPTION = <<<'DESC'
    Drop the oldest messages from your conversation history entirely to free up context space.

    Use this when older messages are no longer relevant and do not need to be preserved in any form.
    Pinned messages are always kept. Tool-call pairs are preserved together. Often most useful with
    message_type "tools" since tool results tend to be large and lose relevance quickly.
    DESC;

    private const PIN_DESCRIPTION = <<<'DESC'
    Pin or unpin messages in the conversation history.

    Pinned messages are protected from eviction during context reduction (summarize or truncate).
    Best for critical context like user-established constraints or key facts that must survive
    compression. Pin sparingly - too many pinned messages limit what can be compressed. Select
    messages using relative references: pin the current exchange, the last N messages, or specific
    indices.
    DESC;

    private function __construct()
    {
    }

    /** @return list<Tool> */
    public static function all(): array
    {
        return [
            self::summarizeContext(),
            self::truncateContext(),
            self::pinContext(),
        ];
    }

    /** Compress the oldest messages into a model-generated summary. */
    public static function summarizeContext(): Tool
    {
        return new FunctionTool(
            'summarize_context',
            self::SUMMARIZE_DESCRIPTION,
            self::summarizeSchema(),
            static fn (array $input, ToolContext $toolContext): string => self::runSummarize(
                $input,
                $toolContext,
            ),
        );
    }

    /** Drop the oldest messages from the conversation history entirely. */
    public static function truncateContext(): Tool
    {
        return new FunctionTool(
            'truncate_context',
            self::TRUNCATE_DESCRIPTION,
            self::truncateSchema(),
            static fn (array $input, ToolContext $toolContext): string => self::runTruncate(
                $input,
                $toolContext,
            ),
        );
    }

    /** Pin or unpin messages so they survive compression. */
    public static function pinContext(): Tool
    {
        return new FunctionTool(
            'pin_context',
            self::PIN_DESCRIPTION,
            self::pinSchema(),
            static fn (array $input, ToolContext $toolContext): string => self::runPin(
                $input,
                $toolContext,
            ),
        );
    }

    /**
     * Identify eligible messages in [0, rangeEnd) and return (eligible, preserved) in
     * original order.
     *
     * The first user message is always preserved to maintain a valid conversation start
     * (many providers reject conversations that don't begin with a user message).
     *
     * @param list<Message> $messages
     * @return array{0: list<Message>, 1: list<Message>}
     */
    private static function collectPreserved(array $messages, int $rangeEnd, MessageType $filter): array
    {
        $eligible = [];
        $preserved = [];
        $foundFirstUser = false;

        for ($index = 0; $index < $rangeEnd; $index++) {
            $message = $messages[$index];
            $isFirstUser = !$foundFirstUser && $message->role === Role::User;
            if ($isFirstUser) {
                $foundFirstUser = true;
            }

            if (
                $isFirstUser
                || MessagePinning::isPinned($messages, $index)
                || !ContextCompression::matchesMessageType($message, $filter)
            ) {
                $preserved[] = $message;
            } else {
                $eligible[] = $message;
            }
        }

        return [$eligible, $preserved];
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function runSummarize(array $input, ToolContext $toolContext): string
    {
        $agent = $toolContext->agent;
        $messages = $agent->messages();
        $originalMessageCount = count($messages);
        $filter = self::resolvedMessageType($input['message_type'] ?? null);
        $preserveRecent = max(
            self::MIN_MESSAGES_FOR_COMPRESSION,
            self::optionInt($input['keep_recent'] ?? null) ?? self::DEFAULT_KEEP_RECENT_MESSAGES,
        );
        $ratio = max(
            self::MIN_SUMMARY_RATIO,
            min(
                self::MAX_SUMMARY_RATIO,
                self::optionFloat($input['summary_ratio'] ?? null) ?? self::DEFAULT_SUMMARY_RATIO,
            ),
        );

        $splitPoint = max(1, (int) ($originalMessageCount * $ratio));
        $splitPoint = min($splitPoint, $originalMessageCount - $preserveRecent);
        if ($splitPoint <= 0) {
            return sprintf(
                'No summarization performed: not enough eligible messages to compress '
                . '(conversation has %d messages, preserving recent %d).',
                $originalMessageCount,
                $preserveRecent,
            );
        }

        $adjustedSplitPoint = ConversationMessageUtils::adjustSplitPointForToolPairs($messages, $splitPoint);
        if ($adjustedSplitPoint === null) {
            return sprintf(
                'No summarization performed: no valid split boundary found from index %d onward '
                . "(requires a message that isn't mid-tool-call). Try a smaller keep_recent, a larger "
                . 'summary_ratio, or use truncate_context with message_type="tools" instead.',
                $splitPoint,
            );
        }
        $splitPoint = $adjustedSplitPoint;

        [$eligible, $preserved] = self::collectPreserved($messages, $splitPoint, $filter);

        if ($eligible === []) {
            return sprintf(
                'No summarization performed: no %s messages found in range '
                . '(conversation has %d messages).',
                self::descriptor($filter),
                $originalMessageCount,
            );
        }

        $model = $agent->model();
        $model = $model instanceof Model ? $model : $agent->auxModel();
        if ($model === null) {
            return 'Summarization requires an auxiliary model.';
        }
        try {
            $summaryMessage = ContextCompression::generateSummary($eligible, $model);
        } catch (\Throwable $err) {
            return sprintf('Summarization failed: %s', $err->getMessage());
        }

        array_splice($messages, 0, $splitPoint, [...$preserved, $summaryMessage]);
        $agent->setMessages(array_values($messages));

        $removed = $originalMessageCount - count($messages);

        return sprintf(
            'Summarized %d %smessage(s). Removed %d message(s), %d remaining.',
            count($eligible),
            self::label($filter),
            $removed,
            count($messages),
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function runTruncate(array $input, ToolContext $toolContext): string
    {
        $agent = $toolContext->agent;
        $messages = $agent->messages();
        $originalMessageCount = count($messages);
        $filter = self::resolvedMessageType($input['message_type'] ?? null);
        $windowSize = max(
            self::MIN_MESSAGES_FOR_COMPRESSION,
            self::optionInt($input['keep_recent'] ?? null) ?? self::DEFAULT_KEEP_RECENT_MESSAGES,
        );

        if ($originalMessageCount <= self::MIN_MESSAGES_FOR_COMPRESSION || $originalMessageCount <= $windowSize) {
            return sprintf('No messages dropped: conversation only has %d messages.', $originalMessageCount);
        }

        $startIndex = $originalMessageCount - $windowSize;
        $trimPoint = ContextCompression::findValidTrimPoint($messages, $startIndex);

        if ($trimPoint >= $originalMessageCount) {
            return sprintf(
                'No messages dropped: no valid trim boundary exists between index %d and '
                . '%d (requires a plain user text message). Try a larger keep_recent or '
                . 'use summarize_context instead.',
                $startIndex,
                $originalMessageCount - 1,
            );
        }

        [$eligible, $preserved] = self::collectPreserved($messages, $trimPoint, $filter);

        if ($eligible === []) {
            return sprintf(
                'No messages dropped: no %s messages found in range '
                . '(conversation has %d messages).',
                self::descriptor($filter),
                $originalMessageCount,
            );
        }

        array_splice($messages, 0, $trimPoint, $preserved);
        $agent->setMessages(array_values($messages));

        $dropped = $originalMessageCount - count($messages);

        return sprintf(
            'Dropped %d %smessage(s). %d remaining.',
            $dropped,
            self::label($filter),
            count($messages),
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function runPin(array $input, ToolContext $toolContext): string
    {
        $messages = $toolContext->agent->messages();
        if ($messages === []) {
            return 'No messages in the conversation.';
        }

        $candidateIndices = self::selectedIndices($input['select'] ?? null, $messages);
        if ($candidateIndices === null) {
            return sprintf(
                'All indices out of range (conversation has %d messages).',
                count($messages),
            );
        }

        $rawFilter = $input['filter'] ?? null;
        if (is_string($rawFilter) && $rawFilter !== '') {
            $targetIndices = array_values(array_filter(
                $candidateIndices,
                static fn (int $index): bool => self::matchesPinFilter($messages[$index], $rawFilter),
            ));
        } else {
            $targetIndices = $candidateIndices;
        }

        if ($targetIndices === []) {
            return 'No matching messages found.';
        }

        $rawAction = $input['action'] ?? null;
        $action = is_string($rawAction) ? $rawAction : 'pin';
        $isPin = $action === 'pin';

        foreach ($targetIndices as $index) {
            $messages = $isPin
                ? MessagePinning::pin($messages, $index)
                : MessagePinning::unpin($messages, $index);
        }
        $toolContext->agent->setMessages($messages);

        $verb = $isPin ? 'Pinned' : 'Unpinned';

        return sprintf('%s %d message(s).', $verb, count($targetIndices));
    }

    /**
     * Resolve the `select` parameter into zero-based message indices.
     *
     * "last_turn" walks back through the entire turn (assistant response, tool
     * results/calls, and the initiating user message). An integer clamps to [0, count]:
     * a negative or zero N selects nothing rather than wrapping around. A list keeps
     * only valid forward indices; negative values must not wrap to the tail. Null is
     * returned when no valid indices exist at all (list selections and unrecognized
     * shapes).
     *
     * @param list<Message> $messages
     * @return list<int>|null
     */
    private static function selectedIndices(mixed $select, array $messages): ?array
    {
        $count = count($messages);

        if ($select === 'last_turn') {
            $indices = [];
            $index = $count - 1;
            while ($index >= 0) {
                $indices[] = $index;
                $message = $messages[$index];
                // Stop after we hit a user text message (the turn boundary).
                if ($message->role === Role::User && self::hasTextBlock($message)) {
                    break;
                }
                $index--;
            }

            return $indices;
        }

        if (is_int($select)) {
            $limit = min(max(0, $select), $count);
            $indices = [];
            for ($offset = 0; $offset < $limit; $offset++) {
                $indices[] = $count - 1 - $offset;
            }

            return $indices;
        }

        if (is_array($select)) {
            $indices = [];
            foreach ($select as $index) {
                if (is_int($index) && $index >= 0 && $index < $count) {
                    $indices[] = $index;
                }
            }

            return $indices === [] ? null : $indices;
        }

        return null;
    }

    /** Return true if the message matches the pin selection filter. */
    private static function matchesPinFilter(Message $message, string $filter): bool
    {
        if ($filter === 'user') {
            return $message->role === Role::User && self::hasTextBlock($message);
        }
        if ($filter === 'assistant') {
            return $message->role === Role::Assistant && self::hasTextBlock($message);
        }
        if ($filter === 'tools') {
            foreach ($message->content as $block) {
                if ($block instanceof ToolUseBlock || $block instanceof ToolResultBlock) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    private static function hasTextBlock(Message $message): bool
    {
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                return true;
            }
        }

        return false;
    }

    private static function resolvedMessageType(mixed $messageType): MessageType
    {
        if ($messageType instanceof MessageType) {
            return $messageType;
        }
        if (is_string($messageType)) {
            return MessageType::tryFrom($messageType) ?? MessageType::All;
        }

        return MessageType::All;
    }

    private static function optionInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }

        return null;
    }

    private static function optionFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        return null;
    }

    private static function descriptor(MessageType $filter): string
    {
        if ($filter === MessageType::All) {
            return 'eligible';
        }

        return sprintf('"%s"', $filter->value);
    }

    private static function label(MessageType $filter): string
    {
        if ($filter === MessageType::All) {
            return '';
        }

        return sprintf('"%s" ', $filter->value);
    }

    /** @return list<string> */
    private static function messageTypeValues(): array
    {
        // Upstream literal order: "tools", "messages", "all".
        return [
            MessageType::Tools->value,
            MessageType::Messages->value,
            MessageType::All->value,
        ];
    }

    /** @return array<string, mixed> */
    private static function summarizeSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'keep_recent' => [
                    'type' => ['integer', 'null'],
                    'description' => 'Minimum number of recent messages to preserve verbatim. Defaults to 10.',
                ],
                'summary_ratio' => [
                    'type' => ['number', 'null'],
                    'description' => 'Fraction of the oldest messages to fold into the summary (0.1-0.8). Defaults to 0.3.',
                ],
                'message_type' => [
                    'anyOf' => [
                        ['type' => 'string', 'enum' => self::messageTypeValues()],
                        ['type' => 'null'],
                    ],
                    'description' => 'Filter which messages to target. "tools" targets only tool use/result messages, '
                        . '"messages" targets only non-tool messages, "all" (default) targets everything.',
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function truncateSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'keep_recent' => [
                    'type' => ['integer', 'null'],
                    'description' => 'Number of most recent messages to keep. Everything older (and unpinned) is dropped. Defaults to 10.',
                ],
                'message_type' => [
                    'anyOf' => [
                        ['type' => 'string', 'enum' => self::messageTypeValues()],
                        ['type' => 'null'],
                    ],
                    'description' => 'Filter which messages to target. "tools" targets only tool use/result messages, '
                        . '"messages" targets only non-tool messages, "all" (default) targets everything.',
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function pinSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'select' => [
                    'anyOf' => [
                        ['type' => 'string'],
                        ['type' => 'integer'],
                        ['type' => 'array', 'items' => ['type' => 'integer']],
                    ],
                    'description' => 'Which messages to target. "last_turn" for the current exchange, a number for the '
                        . 'last N messages, or an array of zero-based indices.',
                ],
                'filter' => [
                    'anyOf' => [
                        ['type' => 'string', 'enum' => ['user', 'assistant', 'tools']],
                        ['type' => 'null'],
                    ],
                    'description' => 'Narrow the selection to only messages matching this filter. "user" matches user text '
                        . 'messages, "assistant" matches assistant text responses, "tools" matches tool call and '
                        . 'tool result messages (pairs are always kept together).',
                ],
                'action' => [
                    'type' => 'string',
                    'enum' => ['pin', 'unpin'],
                    'description' => 'Whether to pin or unpin the selected messages. Defaults to "pin".',
                ],
            ],
            'required' => ['select'],
        ];
    }
}
