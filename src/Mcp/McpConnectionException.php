<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** A transport connection failure, distinct from a malformed or rejected MCP response. */
final class McpConnectionException extends \RuntimeException
{
}
