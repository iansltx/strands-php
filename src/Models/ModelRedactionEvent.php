<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Support\Json;

final readonly class ModelRedactionEvent implements ModelStreamEvent
{
    /**
     * @param array{replaceContent: string}|null $inputRedaction
     * @param array{replaceContent: string, redactedContent?: string}|null $outputRedaction
     */
    public function __construct(public ?array $inputRedaction = null, public ?array $outputRedaction = null)
    {
    }

    public function type(): string
    {
        return 'modelRedactionEvent';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return Json::omitNull([
            'type' => $this->type(),
            'inputRedaction' => $this->inputRedaction,
            'outputRedaction' => $this->outputRedaction,
        ]);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
