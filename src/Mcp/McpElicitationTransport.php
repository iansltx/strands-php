<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** Optional transport capability for server-initiated elicitation on handshake-based sessions. */
interface McpElicitationTransport
{
    public function setElicitationHandler(?McpElicitationHandler $handler): void;
}
