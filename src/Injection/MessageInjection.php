<?php

declare(strict_types=1);

namespace Strands\Injection;

use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;

final class MessageInjection
{
    /** @param callable(InjectionContext): bool|InjectionTrigger $trigger */
    public static function shouldInject(InjectionContext $context, callable|InjectionTrigger $trigger): bool
    {
        if ($trigger === InjectionTrigger::EveryTurn) {
            return true;
        }
        if ($trigger === InjectionTrigger::UserTurn) {
            $last = $context->messages[count($context->messages) - 1] ?? null;
            if ($last === null || $last->role !== Role::User) {
                return false;
            }
            foreach ($last->content as $block) {
                if ($block instanceof ToolResultBlock) {
                    return false;
                }
            }

            return true;
        }
        try {
            return $trigger($context);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function fold(array $messages, string $text): array
    {
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            $message = $messages[$index];
            if ($message->role !== Role::User) {
                continue;
            }
            $hasText = array_any($message->content, static fn (ContentBlock $block): bool => $block instanceof TextBlock);
            $separator = $hasText && !str_starts_with($text, "\n") ? "\n\n" : '';
            $messages[$index] = new Message(
                $message->role,
                [...$message->content, new TextBlock($separator . $text)],
                $message->metadata,
                $message->trackingId
            );
            break;
        }

        return array_values($messages);
    }
}
