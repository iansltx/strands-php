<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Types\BidiAudioStreamEvent;
use Strands\Experimental\Bidi\Types\BidiInterruptionEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;

final class BidiAudioOutput implements BidiOutput
{
    private int $sampleRate = 16000;

    private int $channels = 1;

    public function __construct(private readonly BidiAudioBuffer $buffer = new BidiAudioBuffer())
    {
    }

    public function start(BidiAgent $agent): void
    {
        $audio = $agent->model()->config()['audio'] ?? [];
        if (!is_array($audio)) {
            return;
        }

        $this->sampleRate = (int) ($audio['output_rate'] ?? $this->sampleRate);
        $this->channels = (int) ($audio['channels'] ?? $this->channels);
    }

    public function stop(): void
    {
        $this->buffer->clear();
    }

    public function write(BidiOutputEvent $event): void
    {
        if ($event instanceof BidiAudioStreamEvent) {
            $decoded = base64_decode($event->audio, true);
            if ($decoded === false) {
                throw new \InvalidArgumentException('Audio stream event contains invalid base64 audio.');
            }
            $this->buffer->put($decoded);
        }

        if ($event instanceof BidiInterruptionEvent) {
            $this->buffer->clear();
        }
    }

    public function readRaw(?int $byteCount = null): string
    {
        return $this->buffer->get($byteCount);
    }

    public function sampleRate(): int
    {
        return $this->sampleRate;
    }

    public function channels(): int
    {
        return $this->channels;
    }
}
