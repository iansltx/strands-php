<?php

declare(strict_types=1);

namespace Strands\Conversation;

use Strands\Messages\Message;

interface ConversationManager
{
    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function prepareMessages(array $messages): array;

    /**
     * @param list<Message> $messages
     * @return list<Message>
     */
    public function reduceContext(
        array $messages,
        ?\Throwable $overflow = null,
    ): array;

    /** @return array<string, mixed> */
    public function exportState(): array;

    /** @param array<string, mixed> $state */
    public function importState(array $state): void;
}
