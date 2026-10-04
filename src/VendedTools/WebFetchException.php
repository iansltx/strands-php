<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Exceptions\ToolException;

/**
 * Raised when a web fetch request fails (mirrors upstream WebFetchError).
 */
class WebFetchException extends ToolException
{
}
