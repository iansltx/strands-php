<?php

declare(strict_types=1);

namespace Strands\Mcp;

final class McpProtocolException extends \RuntimeException
{
    public function __construct(
        public readonly int $jsonRpcCode,
        string $message,
        public readonly mixed $data = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $jsonRpcCode, $previous);
    }
}
