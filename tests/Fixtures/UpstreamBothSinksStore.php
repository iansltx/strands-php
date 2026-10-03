<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Memory\AddMessagesMemoryStore;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\WritableMemoryStore;

/**
 * A writable extraction store implementing both the add and add_messages sinks.
 */
final class UpstreamBothSinksStore extends ExtractionSinkStore implements WritableMemoryStore, AddMessagesMemoryStore
{
    public function __construct(MemoryStoreConfig $configuration)
    {
        parent::__construct($configuration);
    }
}
