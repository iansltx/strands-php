<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Messages\Message;

/**
 * Transforms conversation messages into discrete, searchable entries.
 *
 * Optional on a store's ExtractionConfig: when absent, the manager passes
 * messages straight to the store's addMessages (the no-extractor passthrough),
 * which is the right path for backends that extract server-side.
 */
interface Extractor
{
    /**
     * Extract entries from a batch of messages.
     *
     * @param list<Message> $messages
     * @return list<ExtractionResult>
     */
    public function extract(array $messages, ?ExtractorContext $context = null): array;
}
