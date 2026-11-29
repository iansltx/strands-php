<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\Cancellation;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Models\AudioStreamConfig;
use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiBargeInEvent;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Runtime\StopAll;

/** @internal */
final class AudioOutputStream implements OutputStream
{
    private ?AudioStreamConfig $format = null;

    public function __construct(
        private readonly AudioDevice $device,
        private readonly AudioIOConfig $config,
        private readonly OutputStream $console,
    ) {
    }

    public function start(BidiAgent $agent): void
    {
        if ($this->format !== null) {
            throw new \LogicException('Audio output is already running.');
        }
        $formats = AudioIO::formats($agent, $this->config, AudioDirection::Output);
        $this->device->start(AudioDirection::Output, $formats, $this->config);
        $this->format = $formats->output;
        $this->console->start($agent);
    }

    public function write(BidiOutputEvent $event, Cancellation $cancellation): void
    {
        $format = $this->format ?? throw new \LogicException('Start audio output before writing.');
        $cancellation->throwIfRequested();
        $this->console->write($event, $cancellation);
        if ($event instanceof BidiBargeInEvent) {
            $this->device->clearPlayback($cancellation);
        } elseif ($event instanceof BidiAudioDeltaEvent) {
            if ($event->format !== $format->format || $event->sampleRate !== $format->sampleRate || $event->channels !== $format->channels) {
                throw new \InvalidArgumentException('Audio output does not match the device format.');
            }
            $pcm = base64_decode($event->audio, true);
            if ($pcm === false || strlen($pcm) % ($format->channels * 2) !== 0) {
                throw new \InvalidArgumentException('Audio output must contain complete base64-encoded PCM frames.');
            }
            if ($pcm !== '') {
                $this->device->play($pcm, $cancellation);
            }
        }
    }

    public function stop(): void
    {
        if ($this->format !== null) {
            $this->format = null;
            StopAll::run([$this->console->stop(...), fn () => $this->device->stop(AudioDirection::Output)]);
        }
    }
}
