<?php

declare(strict_types=1);

namespace Strands\VendedTools;

/**
 * Raised when an mcp_router tool operation fails.
 *
 * Ported from the upstream `MCPRouterToolError(RuntimeError)`.
 */
final class McpRouterToolError extends \RuntimeException
{
}
