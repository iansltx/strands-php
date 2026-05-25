<?php

declare(strict_types=1);

namespace Strands\Tools;

final readonly class ToolStreamEvent implements \JsonSerializable
{
    public function __construct(public mixed $data = null)
    {
    }

    /** @return array{type: string, data: mixed} */
    public function toArray(): array
    {
        return ['type' => 'toolStreamEvent', 'data' => $this->data];
    }

    /** @return array{type: string, data: mixed} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
