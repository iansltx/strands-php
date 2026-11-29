<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

final readonly class AudioProcessorConfig
{
    public function __construct(
        public bool $echoCancellation = true,
        public int $streamDelayMilliseconds = 0,
    ) {
        if ($streamDelayMilliseconds < 0 || $streamDelayMilliseconds > 1_000 || (!$echoCancellation && $streamDelayMilliseconds !== 0)) {
            throw new \InvalidArgumentException('Audio stream delay must be from 0 to 1000 milliseconds and requires echo cancellation.');
        }
    }
}
