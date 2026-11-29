<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

final readonly class AudioConfiguration
{
    public function __construct(public AudioStreamConfig $input, public AudioStreamConfig $output)
    {
    }

    public static function pcm(int $inputRate, int $outputRate): self
    {
        return new self(new AudioStreamConfig('pcm', $inputRate), new AudioStreamConfig('pcm', $outputRate));
    }
}
