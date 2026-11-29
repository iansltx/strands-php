<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Agent\Agent;
use Strands\Agent\LocalAgent;
use Strands\ContextManager\Agentic\ContextCompression;
use Strands\Messages\ContentBlock;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

/** @internal */
final class SubagentContext
{
    private const string FORK_PREAMBLE = 'The conversation so far is the parent agent\'s. You are the subagent it delegated to '
        . 'at this point. Its task for you follows.';
    private const string CONTEXT_PREAMBLE = 'The conversation above is the parent agent\'s. Each turn begins with its role. '
        . 'Indented lines are a continuation of the current turn. The task the parent delegated to you follows.';
    private const string FRAMING_END = "</parent_context>\n\n" . self::CONTEXT_PREAMBLE . "\n\n";

    /** @return string|list<ContentBlock> */
    public static function prepare(LocalAgent $parent, Agent $child, string $task, string $mode, ?int $lastMessages): string|array
    {
        if ($mode === 'none') {
            return $task;
        }

        $messages = $parent->messages();
        if ($mode === 'no_tools') {
            $context = self::renderText($lastMessages === null ? $messages : array_slice($messages, -$lastMessages));

            return $context === '' ? $task : "<parent_context>\n" . $context . "\n" . self::FRAMING_END . $task;
        }

        $history = self::forkHistory($messages, $lastMessages);
        if ($history === []) {
            return $task;
        }
        $last = $history[array_key_last($history)];
        $prompt = [new TextBlock(self::FORK_PREAMBLE . "\n\n" . $task)];
        if ($last->role === Role::User) {
            array_pop($history);
            $prompt = [...$last->content, ...$prompt];
        }
        $child->setMessages($history);

        return $prompt;
    }

    /** @param list<Message> $messages */
    private static function renderText(array $messages): string
    {
        $lines = [];
        foreach ($messages as $message) {
            $text = [];
            foreach ($message->content as $block) {
                if ($block instanceof TextBlock) {
                    $text[] = $block->text;
                }
            }
            $turn = trim(implode(' ', $text));
            if (str_starts_with($turn, "<parent_context>\n")) {
                $end = strpos($turn, self::FRAMING_END);
                if ($end !== false) {
                    $turn = substr($turn, $end + strlen(self::FRAMING_END));
                }
            }
            if ($turn !== '') {
                $lines[] = $message->role->value . ': ' . str_replace("\n", "\n  ", $turn);
            }
        }

        return str_replace(['<parent_context>', '</parent_context>'], ['<\\parent_context>', '<\\/parent_context>'], implode("\n", $lines));
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    private static function forkHistory(array $messages, ?int $lastMessages): array
    {
        $answered = [];
        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResultBlock) {
                    $answered[$block->toolUseId] = true;
                }
            }
        }

        $forked = [];
        foreach ($messages as $message) {
            $content = array_values(array_filter($message->content, static fn (ContentBlock $block): bool =>
                !$block instanceof ReasoningBlock && !$block instanceof InjectedBlock
                && (!$block instanceof ToolUseBlock || isset($answered[$block->toolUseId]))));
            if ($content === []) {
                continue;
            }
            $last = $forked[count($forked) - 1] ?? null;
            if ($last?->role === $message->role) {
                array_pop($forked);
                $content = [...$last->content, ...$content];
            }
            $forked[] = new Message($message->role, $content);
        }

        $start = $lastMessages === null ? 0 : max(count($forked) - $lastMessages, 0);
        while ($start > 0 && ContextCompression::findValidTrimPoint(array_slice($forked, $start, 2), 0) !== 0) {
            $start--;
        }

        return array_slice($forked, $start);
    }
}
