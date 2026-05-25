<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiAudioStreamEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_audio_stream';

    public function __construct(
        public string $audio,
        public string $format,
        public int $sampleRate,
        public int $channels,
    ) {
        self::assertIn($this->format, ['pcm', 'wav', 'opus', 'mp3'], 'format');
        self::assertIn($this->sampleRate, [16000, 24000, 48000], 'sample_rate');
        self::assertIn($this->channels, [1, 2], 'channels');
    }

    /** @return array{type: string, audio: string, format: string, sample_rate: int, channels: int} */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'audio' => $this->audio,
            'format' => $this->format,
            'sample_rate' => $this->sampleRate,
            'channels' => $this->channels,
        ];
    }
}
