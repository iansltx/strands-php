<?php

declare(strict_types=1);

namespace Strands\Mcp;

/**
 * A single MCP progress notification emitted by the server during tool execution.
 *
 * `total` and `message` are null when the server does not provide them, matching
 * the upstream progress callback contract.
 */
final readonly class McpProgress implements \JsonSerializable
{
    public function __construct(
        public string $progressToken = '',
        public float $progress = 0.0,
        public ?float $total = null,
        public ?string $message = null,
        /** @var array<string, mixed> */
        public array $raw = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $token = $data["progressToken"] ?? "";
        $progress = $data["progress"] ?? 0;
        $total = $data["total"] ?? null;
        $message = $data["message"] ?? null;

        return new self(
            is_string($token) ? $token : "",
            is_numeric($progress) ? (float) $progress : 0.0,
            is_numeric($total) ? (float) $total : null,
            is_string($message) ? $message : null,
            $data,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = $this->raw;
        $data["progressToken"] = $this->progressToken;
        $data["progress"] = $this->progress;

        if ($this->total !== null) {
            $data["total"] = $this->total;
        }

        if ($this->message !== null) {
            $data["message"] = $this->message;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
