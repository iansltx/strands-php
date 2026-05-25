<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

final readonly class SwarmHandoff implements \JsonSerializable
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $fromMemberId,
        public string $toMemberId,
        public string $message,
        public array $metadata = [],
    ) {
        if ($fromMemberId === '' || $toMemberId === '') {
            throw new \InvalidArgumentException(
                'Swarm handoff member ids must be non-empty strings.',
            );
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'fromMemberId' => $this->fromMemberId,
            'toMemberId' => $this->toMemberId,
            'message' => $this->message,
            'metadata' => $this->metadata,
        ];
    }
}
