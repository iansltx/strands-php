<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiConnectionStopEvent extends BidiEvent
{
    public const string TYPE = 'bidi_connection_stop';

    public function __construct(
        public string $connectionId,
        public string $reason,
    ) {
        Wire::literal($reason, ['user_request']);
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
            'connection_id' => $this->connectionId,
            'reason' => $this->reason,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self(
            Wire::string($data, 'connection_id'),
            Wire::string($data, 'reason'),
        );
    }
}
