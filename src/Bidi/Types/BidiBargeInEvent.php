<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiBargeInEvent extends BidiEvent
{
    public const string TYPE = 'bidi_barge_in';

    public function type(): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self();
    }
}
