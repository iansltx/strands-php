<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Storage\Storage;

/**
 * Configuration for the L1 archive. Storage defaults to the agent's storage
 * (or in-memory) when omitted. An explicit NamespacedStorage is used as the
 * exact shared archive root; other storage remains scoped per session and agent.
 * retrievalTool controls whether the retrieve_context tool is registered.
 */
readonly class ArchiveConfig
{
    public function __construct(
        public ?Storage $storage = null,
        public bool $retrievalTool = true,
    ) {
    }
}
