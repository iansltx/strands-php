<?php

declare(strict_types=1);

namespace Strands\VendedTools;

/**
 * Raised when an A2A client tool operation fails.
 *
 * Ported from the upstream `A2AClientError(RuntimeError)`.
 */
final class A2AClientToolError extends \RuntimeException
{
}
