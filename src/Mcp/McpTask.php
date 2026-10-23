<?php

declare(strict_types=1);

namespace Strands\Mcp;

abstract readonly class McpTask implements \JsonSerializable
{
    public string $taskId;
    public McpTaskStatus $status;
    public ?string $statusMessage;
    public string $createdAt;
    public string $lastUpdatedAt;
    public ?int $ttlMs;
    public ?int $pollIntervalMs;

    /** @param array<string, mixed> $raw */
    public function __construct(private array $raw)
    {
        if (isset($raw['_meta']) && !is_array($raw['_meta'])) {
            throw new \UnexpectedValueException('MCP task metadata must be an object.');
        }
        $id = $raw['taskId'] ?? null;
        $status = $raw['status'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($status) || McpTaskStatus::tryFrom($status) === null) {
            throw new \UnexpectedValueException('MCP task requires a non-empty taskId and a valid status.');
        }
        $this->taskId = $id;
        $this->status = McpTaskStatus::from($status);
        $message = $raw['statusMessage'] ?? null;
        if ($message !== null && !is_string($message)) {
            throw new \UnexpectedValueException('MCP task statusMessage must be a string.');
        }
        $this->statusMessage = $message;
        $created = $raw['createdAt'] ?? null;
        $updated = $raw['lastUpdatedAt'] ?? null;
        if (!is_string($created) || !is_string($updated)) {
            throw new \UnexpectedValueException('MCP task timestamps are required.');
        }
        if (self::timestamp($updated) < self::timestamp($created)) {
            throw new \UnexpectedValueException('MCP task lastUpdatedAt must not precede createdAt.');
        }
        $this->createdAt = $created;
        $this->lastUpdatedAt = $updated;
        if (!array_key_exists('ttlMs', $raw)) {
            throw new \UnexpectedValueException('MCP task ttlMs is required.');
        }
        $this->ttlMs = self::nonNegativeInteger($raw['ttlMs'], 'ttlMs');
        $this->pollIntervalMs = self::nonNegativeInteger($raw['pollIntervalMs'] ?? null, 'pollIntervalMs');
    }

    public static function timestamp(string $value): \DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-](\d{2}):(\d{2}))$/D', $value, $offset) !== 1) {
            throw new \UnexpectedValueException('MCP task timestamps require ISO 8601 with a UTC offset.');
        }
        if (isset($offset[1], $offset[2]) && ((int) $offset[1] > 23 || (int) $offset[2] > 59)) {
            throw new \UnexpectedValueException('Invalid MCP task timestamp UTC offset.');
        }
        // Python datetime compares instants at microsecond precision too.
        $normalized = preg_replace('/(\.\d{6})\d+/', '$1', $value) ?? $value;
        try {
            $parsed = new \DateTimeImmutable($normalized);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                throw new \UnexpectedValueException('Invalid MCP task timestamp.');
            }
            return $parsed;
        } catch (\Exception $exception) {
            throw new \UnexpectedValueException('Invalid MCP task timestamp.', previous: $exception);
        }
    }

    private static function nonNegativeInteger(mixed $value, string $field): ?int
    {
        if ($value !== null && (!is_int($value) || $value < 0)) {
            throw new \UnexpectedValueException('MCP task ' . $field . ' must be a non-negative integer or null.');
        }
        return $value;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->raw;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
