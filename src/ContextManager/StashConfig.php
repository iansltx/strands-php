<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Storage\Storage;

/**
 * Configuration for the L1 stash. Storage defaults to the agent's storage
 * (or in-memory) when omitted. An explicit NamespacedStorage is used as the
 * exact shared stash root; other storage remains scoped per session and agent.
 * retrievalTool controls whether the retrieve_context tool is registered.
 */
final readonly class StashConfig
{
    public function __construct(
        public ?Storage $storage = null,
        public bool $retrievalTool = true,
    ) {
    }
}
