<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\StopReason;

final readonly class ModelMessageStopEvent implements ModelStreamEvent
{
    /** @param array<string, mixed>|null $additionalModelResponseFields */
    public function __construct(
        public StopReason $stopReason,
        public ?array $additionalModelResponseFields = null,
    ) {
    }

    public function type(): string
    {
        return 'modelMessageStopEvent';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['type' => $this->type(), 'stopReason' => $this->stopReason->value];
        if ($this->additionalModelResponseFields !== null) {
            $data['additionalModelResponseFields'] = $this->additionalModelResponseFields;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
