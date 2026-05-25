<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class ModelContentBlockDeltaEvent implements ModelStreamEvent
{
    /** @param array<string, mixed> $delta */
    public function __construct(public array $delta)
    {
    }

    public function type(): string
    {
        return 'modelContentBlockDeltaEvent';
    }

    /** @return array{type: string, delta: array<string, mixed>} */
    public function toArray(): array
    {
        return ['type' => $this->type(), 'delta' => $this->delta];
    }

    /** @return array{type: string, delta: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
