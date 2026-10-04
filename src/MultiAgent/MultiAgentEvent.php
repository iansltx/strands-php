<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

final readonly class MultiAgentEvent implements \JsonSerializable
{
    public function __construct(
        public string $type,
        public mixed $data = null,
        public readonly ?MultiAgentOrchestrator $source = null,
    ) {
        if ($type === "") {
            throw new \InvalidArgumentException(
                "Multi-agent event type must be a non-empty string.",
            );
        }
    }

    /** @return array{type: string, data: mixed} */
    public function jsonSerialize(): array
    {
        return ["type" => $this->type, "data" => $this->data];
    }
}
