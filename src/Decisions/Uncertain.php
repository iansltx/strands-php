<?php

declare(strict_types=1);

namespace Strands\Decisions;

final readonly class Uncertain implements \JsonSerializable, \Stringable
{
    public function __construct(public ?string $reason = null)
    {
    }

    public function __toString(): string
    {
        return $this->reason === null ? 'Uncertain' : 'Uncertain(' . $this->reason . ')';
    }

    /** @return array{uncertain: true, reason?: string} */
    public function jsonSerialize(): array
    {
        return $this->reason === null ? ['uncertain' => true] : ['uncertain' => true, 'reason' => $this->reason];
    }
}
