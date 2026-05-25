<?php

declare(strict_types=1);

namespace Strands\Agent;

final readonly class AgentEvent implements \JsonSerializable
{
    public function __construct(public string $type, public mixed $data = null)
    {
    }

    /** @return array{type: string, data: mixed} */
    public function jsonSerialize(): array
    {
        return ['type' => $this->type, 'data' => $this->data];
    }
}
