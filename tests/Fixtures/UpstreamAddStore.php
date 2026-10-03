<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\WritableMemoryStore;

/**
 * A writable extraction store implementing only the add sink.
 */
final class UpstreamAddStore extends ExtractionSinkStore implements WritableMemoryStore
{
    public function __construct(MemoryStoreConfig $configuration)
    {
        parent::__construct($configuration);
    }
}
