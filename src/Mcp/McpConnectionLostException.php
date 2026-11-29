<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** A connection or server session that can no longer receive requests. */
final class McpConnectionLostException extends McpConnectionException
{
}
