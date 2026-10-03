<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Memory\AddMessagesMemoryStore;
use Strands\Memory\MemoryStoreConfig;

/**
 * A writable extraction store implementing only the add_messages sink
 * (server-side extraction).
 */
final class UpstreamAddMessagesStore extends ExtractionSinkStore implements AddMessagesMemoryStore
{
    public function __construct(MemoryStoreConfig $configuration)
    {
        parent::__construct($configuration);
    }
}
