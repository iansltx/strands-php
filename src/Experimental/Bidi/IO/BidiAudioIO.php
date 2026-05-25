<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

final readonly class BidiAudioIO
{
    public function __construct(private ?int $bufferSize = null)
    {
    }

    public function input(): BidiAudioInput
    {
        return new BidiAudioInput(new BidiAudioBuffer($this->bufferSize));
    }

    public function output(): BidiAudioOutput
    {
        return new BidiAudioOutput(new BidiAudioBuffer($this->bufferSize));
    }
}
