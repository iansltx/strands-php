<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiTranscriptStartEvent extends BidiEvent
{
    public const string TYPE = 'bidi_transcript_start';

    public string $role;

    public function __construct(
        string $role,
        public string $contentId,
    ) {
        $this->role = Wire::role($role);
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
            'role' => $this->role,
            'content_id' => $this->contentId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self(
            Wire::role($data['role'] ?? null),
            Wire::string($data, 'content_id'),
        );
    }
}
