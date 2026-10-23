<?php

declare(strict_types=1);

namespace Strands\Mcp;

abstract readonly class McpTaskAcknowledgement implements \JsonSerializable
{
    /** @param array<string, mixed> $value */
    public function __construct(private array $value)
    {
        if (isset($value['_meta']) && !is_array($value['_meta'])) {
            throw new \UnexpectedValueException('MCP task acknowledgement metadata must be an object.');
        }
        if (($value['resultType'] ?? null) !== 'complete') {
            throw new \UnexpectedValueException('MCP task acknowledgement requires resultType complete.');
        }
        foreach (['taskId', 'status', 'statusMessage', 'createdAt', 'lastUpdatedAt', 'ttlMs', 'pollIntervalMs', 'inputRequests', 'result', 'error'] as $key) {
            if (array_key_exists($key, $value)) {
                throw new \UnexpectedValueException('MCP task acknowledgement must not contain task state.');
            }
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->value;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
