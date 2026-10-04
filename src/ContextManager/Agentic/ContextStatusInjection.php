<?php

declare(strict_types=1);

namespace Strands\ContextManager\Agentic;

use Strands\Hooks\BeforeModelCallEvent;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Middleware\InvokeModelContext;
use Strands\Models\ModelMetadata;

/**
 * Middleware that appends a `<context-status>` block to the last message before each
 * model call, reporting projected input-token usage against the context window limit of
 * the model that will actually handle the call. The agent's own messages are not
 * mutated; the last message is copied and the status text appended to the copy.
 *
 * Ports upstream `create_token_usage_middleware`, which is registered on
 * `InvokeModelStage::input()` (upstream `InvokeModelStage.Input`) by the agentic context
 * manager. Registering it on the stage is what makes the reported window follow the model
 * the call is actually routed to, and it keeps the per-call block out of the history the
 * hooks and the context-reduction strategies see.
 *
 * The handler still accepts a {@see BeforeModelCallEvent} so callers that drive it as a
 * hook keep working; the agentic context manager registers the stage handler only, because
 * both paths would otherwise append the block twice.
 */
final class ContextStatusInjection
{
    private function __construct()
    {
    }

    /**
     * Build the handler.
     *
     * @return callable(mixed): mixed An `InvokeModelStage::input()` handler (it receives an
     *   {@see InvokeModelContext} and returns it, transformed in place) that also tolerates a
     *   {@see BeforeModelCallEvent} for the legacy hook shape.
     */
    public static function create(): callable
    {
        return static function (mixed $context): mixed {
            if ($context instanceof InvokeModelContext) {
                return self::injectIntoStage($context);
            }

            if ($context instanceof BeforeModelCallEvent) {
                self::injectIntoEvent($context);

                return null;
            }

            throw new \TypeError(sprintf(
                'Context status middleware expects an InvokeModelContext or BeforeModelCallEvent, got %s.',
                get_debug_type($context),
            ));
        };
    }

    /**
     * Annotate the stage context. The stage owns a copy of the message list, so the copy
     * replaced here never reaches the agent's history.
     */
    private static function injectIntoStage(InvokeModelContext $context): InvokeModelContext
    {
        $projectedInputTokens = $context->projectedInputTokens;
        if ($projectedInputTokens === null) {
            return $context;
        }

        $window = $context->model->contextWindowLimit()
            ?? ModelMetadata::DEFAULT_CONTEXT_WINDOW_LIMIT;
        $injected = self::injectStatus($context->messages, $projectedInputTokens, $window);
        if ($injected === null) {
            return $context;
        }

        [$messages, $appended] = $injected;
        $context->messages = $messages;
        $context->dynamicTrailingBlocks += $appended;

        return $context;
    }

    /**
     * Annotate a hook event, for callers driving the middleware before the stage existed.
     */
    private static function injectIntoEvent(BeforeModelCallEvent $event): void
    {
        $projectedInputTokens = $event->projectedInputTokens;
        if ($projectedInputTokens === null) {
            return;
        }

        $window = ($event->model ?? $event->agent->model())->contextWindowLimit()
            ?? ModelMetadata::DEFAULT_CONTEXT_WINDOW_LIMIT;
        $injected = self::injectStatus($event->messages, $projectedInputTokens, $window);
        if ($injected === null) {
            return;
        }

        [$messages, $appended] = $injected;
        $event->messages = $messages;
        $event->dynamicTrailingBlocks += $appended;
    }

    /**
     * Copy the last message with the status block appended.
     *
     * @param list<Message> $messages
     *
     * @return array{list<Message>, int}|null The rewritten list plus the
     *   `dynamicTrailingBlocks` increment, or null when there is no message to annotate.
     */
    private static function injectStatus(
        array $messages,
        int $projectedInputTokens,
        int $contextWindowLimit,
    ): ?array {
        if ($messages === []) {
            return null;
        }

        $remaining = max(0, $contextWindowLimit - $projectedInputTokens);
        $percentUsed = $projectedInputTokens / $contextWindowLimit * 100;

        $statusText = "\n\n<context-status>\n"
            . '<used>' . number_format($projectedInputTokens, 0) . ' / ' . number_format($contextWindowLimit, 0)
            . ' tokens (' . number_format($percentUsed, 1) . '%)</used>' . "\n"
            . '<remaining>~' . number_format($remaining, 0) . ' tokens</remaining>' . "\n"
            . '</context-status>';

        $lastIndex = count($messages) - 1;
        $lastMessage = $messages[$lastIndex];
        // Metadata carries over; the tracking id does not, matching upstream's `replace()`
        // with a fresh message dict. The per-call block is not part of the tracked turn.
        $messages[$lastIndex] = new Message(
            $lastMessage->role,
            [...$lastMessage->content, new TextBlock($statusText)],
            $lastMessage->metadata,
        );

        // The live token count makes this block per-call, so a cache point must stay ahead of
        // it. Only counted for a user message: elsewhere it would move the cache point off an
        // unrelated message.
        return [$messages, $lastMessage->role === Role::User ? 1 : 0];
    }
}
