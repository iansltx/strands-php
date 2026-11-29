<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiConnectionStartEvent extends BidiEvent
{
    public const string TYPE = 'bidi_connection_start';

    public function __construct(
        public string $connectionId,
        public string $model,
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
            'connection_id' => $this->connectionId,
            'model' => $this->model,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self(
            Wire::string($data, 'connection_id'),
            Wire::string($data, 'model'),
        );
    }
}
