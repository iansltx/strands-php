<?php

declare(strict_types=1);

namespace Strands\Mcp;

/**
 * Raised when a server keeps answering with an input-required result past the
 * round cap, mirroring the upstream `InputRequiredRoundsExceededError`.
 */
final class McpInputRequiredRoundsExceededException extends \RuntimeException
{
    public function __construct(public readonly int $maxRounds)
    {
        parent::__construct(
            sprintf('MCP server returned an input-required result for %d rounds.', $maxRounds),
        );
    }
}
