<?php

declare(strict_types=1);

namespace Strands\VendedTools;

/**
 * The command union accepted by the mcp_router tool.
 *
 * Ported from the upstream `Literal["connect", "list_connections", "list_tools",
 * "call_tool", "disconnect"]` parameter annotation on mcp_router_tool.
 */
enum McpRouterCommand: string
{
    case Connect = 'connect';
    case ListConnections = 'list_connections';
    case ListTools = 'list_tools';
    case CallTool = 'call_tool';
    case Disconnect = 'disconnect';
}
