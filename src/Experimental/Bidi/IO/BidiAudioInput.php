<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Types\BidiAudioInputEvent;

final class BidiAudioInput implements BidiInput
{
    private int $sampleRate = 16000;

    private int $channels = 1;

    private string $format = 'pcm';

    public function __construct(private readonly BidiAudioBuffer $buffer = new BidiAudioBuffer())
    {
    }

    public function start(BidiAgent $agent): void
    {
        $audio = $agent->model()->config()['audio'] ?? [];
        if (!is_array($audio)) {
            return;
        }

        $this->sampleRate = (int) ($audio['input_rate'] ?? $this->sampleRate);
        $this->channels = (int) ($audio['channels'] ?? $this->channels);
        $this->format = (string) ($audio['format'] ?? $this->format);
    }

    public function stop(): void
    {
        $this->buffer->clear();
    }

    public function read(): ?BidiAudioInputEvent
    {
        if ($this->buffer->isEmpty()) {
            return null;
        }

        return new BidiAudioInputEvent(
            audio: base64_encode($this->buffer->get()),
            format: $this->format,
            sampleRate: $this->sampleRate,
            channels: $this->channels,
        );
    }

    public function appendRaw(string $bytes): void
    {
        $this->buffer->put($bytes);
    }
}
