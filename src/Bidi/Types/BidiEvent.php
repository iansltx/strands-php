<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

abstract readonly class BidiEvent implements BidiOutputEvent
{
    abstract public function type(): string;

    /** @return array<string, mixed> */
    abstract public function toArray(): array;

    /** @return array<string, mixed> */
    final public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    protected static function checkType(array $data, string $type): void
    {
        if (($data['type'] ?? null) !== $type) {
            throw new \InvalidArgumentException('Unexpected event type.');
        }
    }
}
