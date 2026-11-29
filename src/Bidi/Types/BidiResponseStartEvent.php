<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiResponseStartEvent extends BidiEvent
{
    public const string TYPE = 'bidi_response_start';

    public function __construct(
        public string $responseId,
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
            'response_id' => $this->responseId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self(
            Wire::string($data, 'response_id'),
        );
    }
}
