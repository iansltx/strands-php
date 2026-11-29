<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiReasoningBlockEvent extends BidiEvent
{
    public const string TYPE = 'bidi_reasoning_block';

    public function __construct(
        public string $text,
        public string $contentId,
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
            'text' => $this->text,
            'content_id' => $this->contentId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self(
            Wire::string($data, 'text'),
            Wire::string($data, 'content_id'),
        );
    }
}
