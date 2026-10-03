<?php

declare(strict_types=1);

namespace Strands\Memory;

use Strands\Messages\Message;

/**
 * Ingests a batch of conversation messages, preserving role structure.
 *
 * The sink for extraction without a client-side extractor: the manager hands
 * the filtered batch straight here. The resolved value is store-specific.
 */
interface AddMessagesMemoryStore extends MemoryStore
{
    /**
     * @param list<Message> $messages
     */
    public function addMessages(array $messages, ?AddMessagesContext $context = null): mixed;
}
