<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiAudioDeltaEvent extends BidiEvent
{
    public const string TYPE = 'bidi_audio_delta';

    public function __construct(
        public string $audio,
        public string $format,
        public int $sampleRate,
        public int $channels,
        public string $contentId,
    ) {
        Wire::literal($format, ['pcm', 'wav', 'opus', 'mp3']);
        Wire::literal($channels, [1, 2]);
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
            'audio' => $this->audio,
            'format' => $this->format,
            'sample_rate' => $this->sampleRate,
            'channels' => $this->channels,
            'content_id' => $this->contentId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self(
            Wire::string($data, 'audio'),
            Wire::string($data, 'format'),
            Wire::int($data, 'sample_rate'),
            Wire::int($data, 'channels'),
            Wire::string($data, 'content_id'),
        );
    }
}
