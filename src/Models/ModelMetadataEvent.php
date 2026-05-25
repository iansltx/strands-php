<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Support\Json;

final readonly class ModelMetadataEvent implements ModelStreamEvent
{
    public function __construct(public ?Usage $usage = null, public ?Metrics $metrics = null, public mixed $trace = null)
    {
    }

    public function type(): string
    {
        return 'modelMetadataEvent';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return Json::omitNull([
            'type' => $this->type(),
            'usage' => $this->usage?->toArray(),
            'metrics' => $this->metrics?->toArray(),
            'trace' => $this->trace,
        ]);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
