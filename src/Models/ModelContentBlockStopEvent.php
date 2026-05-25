<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class ModelContentBlockStopEvent implements ModelStreamEvent
{
    public function type(): string
    {
        return 'modelContentBlockStopEvent';
    }

    /** @return array{type: string} */
    public function toArray(): array
    {
        return ['type' => $this->type()];
    }

    /** @return array{type: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
