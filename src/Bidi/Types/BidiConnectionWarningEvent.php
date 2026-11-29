<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiConnectionWarningEvent extends BidiEvent
{
    public const string TYPE = 'bidi_connection_warning';

    public function __construct(
        public float $timeLeftS,
    ) {
    }

    public function type(): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'time_left_s' => $this->timeLeftS,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self(
            Wire::float($data, 'time_left_s'),
        );
    }
}
