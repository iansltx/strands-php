<?php

declare(strict_types=1);

namespace Strands\Mcp;

/**
 * Called after the server announces a tools list-changed notification and the
 * client has refreshed its cached tool list.
 *
 * Implemented by a plain callable as well; the handler receives the previous
 * tool names and the refreshed tools so a caller can diff the two sets.
 */
interface McpToolsChangedHandler
{
    /**
     * @param list<string> $previousNames
     * @param list<McpTool> $refreshedTools
     */
    public function handle(array $previousNames, array $refreshedTools): void;
}
