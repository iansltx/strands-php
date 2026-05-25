<?php

declare(strict_types=1);

namespace Strands\Conversation;

use Strands\Messages\Message;

final class NullConversationManager implements ConversationManager
{
    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function prepareMessages(array $messages): array
    {
        return $messages;
    }

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function reduceContext(
        array $messages,
        ?\Throwable $overflow = null,
    ): array {
        if ($overflow !== null) {
            throw $overflow;
        }

        return $messages;
    }

    /** @return array<string, mixed> */
    public function exportState(): array
    {
        return [];
    }

    /** @param array<string, mixed> $state */
    public function importState(array $state): void
    {
    }
}
