<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\ContinuationHost;
use Strands\Messages\ContentBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

final class Continuation
{
    /**
     * @param list<ContinuationInput> $deferred
     * @return list<Message>|null
     */
    public static function prepare(
        ContinuationHost $event,
        array &$deferred,
        ?StopReason $stopReason,
    ): ?array {
        if ($stopReason === StopReason::Interrupt) {
            $inputs = $event->takeContinuations();
            if ($inputs !== []) {
                $deferred = [...$deferred, ...$inputs];
            }

            return null;
        }

        if (
            $stopReason !== null
            && $stopReason !== StopReason::EndTurn
            && $stopReason !== StopReason::StopSequence
        ) {
            return null;
        }

        $inputs = [];
        if ($event instanceof AfterInvocationEvent) {
            $inputs = $deferred;
            $deferred = [];
        }
        $inputs = [...$inputs, ...$event->takeContinuations()];
        if ($inputs === []) {
            return null;
        }

        $accepted = [];
        $messages = [];
        foreach ($inputs as $index => $input) {
            try {
                $normalized = self::normalize($input->input);
                if (!self::isComplete($normalized)) {
                    throw new \InvalidArgumentException(
                        'Continuation input must contain a complete message sequence',
                    );
                }
                $messages = [...$messages, ...$normalized];
                $accepted[] = $input;
            } catch (\Throwable $error) {
                $event->stageContinuations([
                    ...$accepted,
                    ...array_slice($inputs, $index + 1),
                ]);
                self::notifyAbandoned($input, $error);
            }
        }

        if ($accepted === []) {
            $event->stageContinuations([]);

            return null;
        }

        $event->stageContinuations($accepted);

        return $messages;
    }

    public static function markAppended(?ContinuationHost $event): void
    {
        if (!$event instanceof ContinuationHost) {
            return;
        }

        foreach ($event->takeContinuations() as $input) {
            if (!$input->onAppended instanceof \Closure) {
                continue;
            }
            try {
                ($input->onAppended)();
            } catch (\Throwable) {
                // Callback failures stay local and do not change the agent result.
            }
        }
    }

    public static function abandon(?ContinuationHost $event, \Throwable $reason): void
    {
        if (!$event instanceof ContinuationHost) {
            return;
        }

        foreach ($event->takeContinuations() as $input) {
            self::notifyAbandoned($input, $reason);
        }
    }

    /**
     * @return list<Message>
     */
    public static function normalize(mixed $input): array
    {
        if ($input instanceof Message) {
            return [$input];
        }
        if (is_string($input) || $input instanceof ContentBlock) {
            return [Message::user($input)];
        }
        if (!is_array($input)) {
            throw new \InvalidArgumentException(
                'Continuation input must contain a complete message sequence',
            );
        }
        if (self::isMessageRecord($input)) {
            return [self::messageFromRecord($input)];
        }
        if ($input === [] || array_is_list($input)) {
            if ($input !== [] && self::isMessageItem($input[0])) {
                $messages = [];
                foreach ($input as $item) {
                    if ($item instanceof Message) {
                        $messages[] = $item;
                        continue;
                    }
                    if (!is_array($item) || !self::isMessageRecord($item)) {
                        throw new \InvalidArgumentException(
                            'Continuation input must contain a complete message sequence',
                        );
                    }
                    $messages[] = self::messageFromRecord($item);
                }

                return $messages;
            }

            return [Message::user($input)];
        }

        throw new \InvalidArgumentException(
            'Continuation input must contain a complete message sequence',
        );
    }

    /** @param list<Message> $messages */
    public static function isComplete(array $messages): bool
    {
        if ($messages === [] || $messages[array_key_last($messages)]->role !== Role::User) {
            return false;
        }

        $pending = [];
        foreach ($messages as $message) {
            if ($pending !== [] && $message->role !== Role::User) {
                return false;
            }

            $next = [];
            foreach ($message->content as $block) {
                if ($block instanceof ToolUseBlock) {
                    if ($message->role !== Role::Assistant || isset($next[$block->toolUseId])) {
                        return false;
                    }
                    $next[$block->toolUseId] = true;
                    continue;
                }
                if ($block instanceof ToolResultBlock) {
                    if ($message->role !== Role::User || !isset($pending[$block->toolUseId])) {
                        return false;
                    }
                    unset($pending[$block->toolUseId]);
                }
            }

            if ($message->role === Role::User && $pending !== []) {
                return false;
            }
            $pending = $next;
        }

        return $pending === [];
    }

    private static function notifyAbandoned(ContinuationInput $input, \Throwable $reason): void
    {
        if (!$input->onAbandoned instanceof \Closure) {
            return;
        }
        try {
            ($input->onAbandoned)($reason);
        } catch (\Throwable) {
            // Callback failures stay local and do not change the agent result.
        }
    }

    /** @param array<mixed> $value */
    private static function isMessageRecord(array $value): bool
    {
        return isset($value['role'], $value['content']) && is_string($value['role']) && is_array($value['content']);
    }

    /** @param array<mixed> $value */
    private static function messageFromRecord(array $value): Message
    {
        if (!self::isMessageRecord($value)) {
            throw new \InvalidArgumentException(
                'Continuation input must contain a complete message sequence',
            );
        }

        $blocks = [];
        foreach ($value['content'] as $block) {
            if (!is_array($block)) {
                throw new \InvalidArgumentException(
                    'Continuation input must contain a complete message sequence',
                );
            }
            $blocks[] = ContentBlockFactory::fromArray($block);
        }
        $metadata = $value['metadata'] ?? null;
        if ($metadata !== null && !is_array($metadata)) {
            throw new \InvalidArgumentException(
                'Continuation input must contain a complete message sequence',
            );
        }
        $trackingId = $value['tracking_id'] ?? ($value['id'] ?? null);
        if ($trackingId !== null && !is_string($trackingId)) {
            throw new \InvalidArgumentException(
                'Continuation input must contain a complete message sequence',
            );
        }

        return new Message(
            Role::from($value['role']),
            $blocks,
            $metadata,
            $trackingId,
        );
    }

    private static function isMessageItem(mixed $value): bool
    {
        return $value instanceof Message || (is_array($value) && self::isMessageRecord($value));
    }
}
