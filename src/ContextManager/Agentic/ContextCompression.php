<?php

declare(strict_types=1);

namespace Strands\ContextManager\Agentic;

use Strands\Conversation\ConversationMessageUtils;
use Strands\Messages\CitationsBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\TextBlock;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Models\StreamResult;

/**
 * Low-level mechanics shared with the context-management compression tools:
 * finding safe trim boundaries that don't break tool-use/tool-result pairs,
 * generating a summary via the model, and filtering messages by type.
 *
 * Ports upstream `agent.conversation_manager.compression.context_compression`
 * helpers used by the agentic context-management tools.
 */
final class ContextCompression
{
    public const DEFAULT_SUMMARIZATION_PROMPT = <<<'PROMPT'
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

    Example format:

    ## Conversation Summary
    * Topic 1: Key information
    * Topic 2: Key information

    ## Tools Executed
    * Tool X: Result Y
    PROMPT;

    private function __construct()
    {
    }

    /** @param Message $message */
    public static function matchesMessageType(Message $message, MessageType $filter): bool
    {
        if ($filter === MessageType::All) {
            return true;
        }

        $hasTool = false;
        foreach ($message->content as $block) {
            if ($block instanceof ToolUseBlock || $block instanceof ToolResultBlock) {
                $hasTool = true;
                break;
            }
        }

        if ($filter === MessageType::Tools) {
            return $hasTool;
        }

        return !$hasTool;
    }

    /**
     * Find a valid trim point for truncation starting at the start index.
     *
     * A valid trim point must:
     * 1. Be a user message (required by most model providers)
     * 2. Not be an orphaned toolResult
     * 3. Not be a toolUse unless its toolResult immediately follows
     *
     * @param list<Message> $messages
     */
    public static function findValidTrimPoint(array $messages, int $startIndex): int
    {
        $trimIndex = $startIndex;
        $count = count($messages);

        while ($trimIndex < $count) {
            $message = $messages[$trimIndex];

            if ($message->role !== Role::User) {
                $trimIndex++;
                continue;
            }

            if (ConversationMessageUtils::hasToolResult($message)) {
                $trimIndex++;
                continue;
            }

            if (ConversationMessageUtils::hasToolUse($message)) {
                $nextHasToolResult = $trimIndex + 1 < $count
                    && ConversationMessageUtils::hasToolResult($messages[$trimIndex + 1]);
                if (!$nextHasToolResult) {
                    $trimIndex++;
                    continue;
                }
            }

            break;
        }

        return $trimIndex;
    }

    /**
     * Generate a summary of the provided messages by calling the model directly.
     *
     * This bypasses the full agent pipeline (lock, metrics, traces, tool loop) and simply
     * asks the underlying model to summarize the conversation.
     *
     * @param list<Message> $messages
     *
     * @throws \RuntimeException When the model fails to produce a response, or its reply
     *   carries no text.
     */
    public static function generateSummary(
        array $messages,
        Model $model,
        ?string $systemPrompt = null,
    ): Message {
        $resolvedSystemPrompt = $systemPrompt ?? self::DEFAULT_SUMMARIZATION_PROMPT;

        $summarizationMessages = [...$messages, Message::user('Please summarize this conversation.')];

        $aggregator = $model->streamAggregated(
            $summarizationMessages,
            new StreamOptions(systemPrompt: $resolvedSystemPrompt),
        );

        try {
            foreach ($aggregator as $streamEvent) {
                // Events are aggregated internally; the final message arrives via getReturn().
            }
            $result = $aggregator->getReturn();
        } catch (\Throwable $exception) {
            // Without a completed response there is no result message to summarize.
            throw new \RuntimeException('Failed to generate summary: no response from model', 0, $exception);
        }

        if (!$result instanceof StreamResult) {
            throw new \RuntimeException('Failed to generate summary: no response from model');
        }

        return self::asUserSummary($result->message);
    }

    /**
     * Re-role a model reply as the user-role summary message kept in history.
     *
     * Only the reply's text is kept: providers reject reasoning and tool-use blocks in
     * user messages (Bedrock: "User messages cannot contain reasoning content").
     *
     * @throws \RuntimeException When the reply carries no text.
     */
    public static function asUserSummary(Message $message): Message
    {
        $textBlocks = [];
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $textBlocks[] = new TextBlock($block->text);
                continue;
            }

            if ($block instanceof CitationsBlock) {
                // A cited reply carries its text nested inside the citations block;
                // URL citations may carry none.
                foreach ($block->content as $cited) {
                    $text = $cited['text'] ?? null;
                    if (is_string($text) && $text !== '') {
                        $textBlocks[] = new TextBlock($text);
                    }
                }
            }
        }

        if ($textBlocks === []) {
            throw new \RuntimeException('Failed to generate summary: model response contained no text');
        }

        return new Message(Role::User, $textBlocks);
    }
}
