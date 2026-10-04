<?php

declare(strict_types=1);

namespace Strands\ContextManager\Agentic;

use Strands\Hooks\BeforeModelCallEvent;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Models\ModelMetadata;

/**
 * Middleware that appends a `<context-status>` block to the last message before each
 * model call, reporting projected input-token usage against the context window limit of
 * the model that will actually handle the call. The original agent messages are not
 * mutated; the last event message is copied and the status text appended to the copy.
 *
 * Ports upstream `create_token_usage_middleware`.
 */
final class ContextStatusInjection
{
    private function __construct()
    {
    }

    public static function create(): callable
    {
        return static function (object $event): void {
            if (!$event instanceof BeforeModelCallEvent) {
                return;
            }

            self::injectStatus($event);
        };
    }

    private static function injectStatus(BeforeModelCallEvent $event): void
    {
        $projectedInputTokens = $event->projectedInputTokens;
        if ($projectedInputTokens === null) {
            return;
        }

        $messages = $event->messages;
        if ($messages === []) {
            return;
        }

        $contextWindowLimit = ($event->model ?? $event->agent->model())->contextWindowLimit()
            ?? ModelMetadata::DEFAULT_CONTEXT_WINDOW_LIMIT;
        $remaining = max(0, $contextWindowLimit - $projectedInputTokens);
        $percentUsed = $projectedInputTokens / $contextWindowLimit * 100;

        $statusText = "\n\n<context-status>\n"
            . '<used>' . number_format($projectedInputTokens, 0) . ' / ' . number_format($contextWindowLimit, 0)
            . ' tokens (' . number_format($percentUsed, 1) . '%)</used>' . "\n"
            . '<remaining>~' . number_format($remaining, 0) . ' tokens</remaining>' . "\n"
            . '</context-status>';

        $lastIndex = count($messages) - 1;
        $lastMessage = $messages[$lastIndex];
        $messages[$lastIndex] = new Message(
            $lastMessage->role,
            [...$lastMessage->content, new TextBlock($statusText)],
            $lastMessage->metadata,
        );
        $event->messages = $messages;

        // The live token count makes this block per-call, so a cache point must stay ahead of
        // it. Only counted for a user message: elsewhere it would move the cache point off an
        // unrelated message.
        if ($lastMessage->role === Role::User) {
            $event->dynamicTrailingBlocks += 1;
        }
    }
}
