<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Messages\Message;

final class Trace implements \JsonSerializable
{
    public string $id;
    public string $name;
    public ?string $rawName;
    public ?string $parentId;
    public float $startTime;
    public ?float $endTime = null;

    /** @var list<Trace> */
    public array $children = [];

    /** @var array<string, mixed> */
    public array $metadata;

    public ?Message $message;

    /** @param array<string, mixed> $metadata */
    public function __construct(
        string $name,
        ?string $parentId = null,
        ?float $startTime = null,
        ?string $rawName = null,
        array $metadata = [],
        ?Message $message = null,
        ?string $id = null,
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException('Trace name cannot be empty.');
        }

        $this->id = $id ?? bin2hex(random_bytes(16));
        $this->name = $name;
        $this->rawName = $rawName;
        $this->parentId = $parentId;
        $this->startTime = $startTime ?? microtime(true);
        $this->metadata = $metadata;
        $this->message = $message;
    }

    public function end(?float $endTime = null): void
    {
        $this->endTime = $endTime ?? microtime(true);
    }

    public function addChild(self $child): void
    {
        $this->children[] = $child;
    }

    public function duration(): ?float
    {
        if ($this->endTime === null) {
            return null;
        }

        return $this->endTime - $this->startTime;
    }

    public function addMessage(Message $message): void
    {
        $this->message = $message;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'raw_name' => $this->rawName,
            'parent_id' => $this->parentId,
            'start_time' => $this->startTime,
            'end_time' => $this->endTime,
            'duration' => $this->duration(),
            'children' => array_map(
                static fn (self $child): array => $child->toArray(),
                $this->children,
            ),
            'metadata' => $this->metadata,
            'message' => $this->message?->toArray(),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
