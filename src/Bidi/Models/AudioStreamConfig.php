<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

final readonly class AudioStreamConfig
{
    public function __construct(
        public string $format,
        public int $sampleRate,
        public int $channels = 1,
    ) {
        if ($format === '' || $sampleRate < 1 || !in_array($channels, [1, 2], true)) {
            throw new \InvalidArgumentException('Audio requires a format, positive sample rate, and one or two channels.');
        }
    }
}
