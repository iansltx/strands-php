<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Storage\Storage;

/** @deprecated Use Archive. */
final class Stash extends Archive
{
    public function __construct(Storage $storage, string $sessionId, string $agentId, bool $customStashNamespace = false)
    {
        parent::__construct($storage, $sessionId, $agentId, customArchiveNamespace: $customStashNamespace);
    }
}
