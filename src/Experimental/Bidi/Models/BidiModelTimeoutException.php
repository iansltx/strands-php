<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

final class BidiModelTimeoutException extends \RuntimeException
{
    /** @param array<string, mixed> $restartConfig */
    public function __construct(string $message, public readonly array $restartConfig = [])
    {
        parent::__construct($message);
    }
}
