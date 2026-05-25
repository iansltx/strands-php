<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class JsonBlock implements ContentBlock
{
    public function __construct(public mixed $json)
    {
    }

    public function type(): string
    {
        return 'jsonBlock';
    }

    /** @return array{json: mixed} */
    public function toArray(): array
    {
        return ['json' => $this->json];
    }

    /** @return array{json: mixed} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{json: mixed} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['json']);
    }
}
