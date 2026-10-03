<?php

declare(strict_types=1);

namespace Strands\Memory;

/**
 * Context the manager supplies to AddMessagesMemoryStore::addMessages().
 *
 * An extension point: fields are added here without changing the addMessages()
 * signature.
 *
 * sequence_numbers: per-message identities aligned one-to-one with the batch
 * (sequence_numbers[i] identifies messages[i]). A retried batch reuses the same
 * numbers, so a store can build an idempotency key that survives retries --
 * unlike a content hash, which collides when two messages share text (e.g.
 * "ok"). Numbers increase with order but may have gaps (a message filtered to
 * empty is dropped while its siblings keep their own numbers), and reset to 0
 * each agent run, so a durable dedup token must combine one with a run-unique
 * id.
 */
final readonly class AddMessagesContext
{
    /**
     * @param list<int>|null $sequenceNumbers
     */
    public function __construct(public ?array $sequenceNumbers = null)
    {
    }
}
