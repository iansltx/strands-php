<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpTaskError
{
    public int $code;
    public string $message;
    public mixed $data;

    /** @param array<string, mixed> $value */
    public function __construct(array $value)
    {
        if (!is_int($value['code'] ?? null) || !is_string($value['message'] ?? null)) {
            throw new \UnexpectedValueException('MCP task error requires integer code and string message.');
        }
        $this->code = $value['code'];
        $this->message = $value['message'];
        $this->data = $value['data'] ?? null;
    }
}
