<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class ModelContentBlockStartEvent implements ModelStreamEvent
{
    /** @param array<string, mixed>|null $start */
    public function __construct(public ?array $start = null)
    {
    }

    public function type(): string
    {
        return 'modelContentBlockStartEvent';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['type' => $this->type()];
        if ($this->start !== null) {
            $data['start'] = $this->start;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
