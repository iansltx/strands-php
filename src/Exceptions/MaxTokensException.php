<?php

declare(strict_types=1);

namespace Strands\Exceptions;

use Strands\Messages\Message;

class MaxTokensException extends ModelException
{
    public function __construct(
        string $message,
        public readonly Message $modelMessage,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
