<?php

declare(strict_types=1);

namespace Strands\A2A;

final readonly class A2AStreamEvent implements \JsonSerializable
{
    /** @param array<string, mixed> $data */
    public function __construct(public string $type, public array $data)
    {
        if ($type === '') {
            throw new \InvalidArgumentException('A2A stream event type must be a non-empty string.');
        }
    }

    /** @return array{type: string, data: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type,
            'data' => $this->data,
        ];
    }
}
