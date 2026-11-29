<?php

declare(strict_types=1);

namespace Strands\Messages;

/** Original content saved by another SDK version. */
final readonly class UnknownBlock implements ContentBlock
{
    /** @param array<string, mixed> $data */
    public function __construct(public array $data)
    {
    }

    public function type(): string
    {
        return 'unknownBlock';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->data;
    }
}
