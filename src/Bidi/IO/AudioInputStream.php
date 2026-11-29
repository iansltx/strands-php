<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\Cancellation;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Types\AudioDelta;

/** @internal */
final class AudioInputStream implements InputStream
{
    private ?int $channels = null;

    public function __construct(private readonly AudioDevice $device, private readonly AudioIOConfig $config)
    {
    }

    public function start(BidiAgent $agent): void
    {
        if ($this->channels !== null) {
            throw new \LogicException('Audio input is already running.');
        }
        $formats = AudioIO::formats($agent, $this->config, AudioDirection::Input);
        $this->device->start(AudioDirection::Input, $formats, $this->config);
        $this->channels = $formats->input->channels;
    }

    public function read(Cancellation $cancellation): ?AudioDelta
    {
        $channels = $this->channels ?? throw new \LogicException('Start audio input before reading.');
        $pcm = $this->device->capture($cancellation);
        if ($pcm === null) {
            return null;
        }
        if (strlen($pcm) % ($channels * 2) !== 0) {
            throw new \UnexpectedValueException('The microphone returned a partial PCM frame.');
        }

        return new AudioDelta('pcm', ['bytes' => $pcm]);
    }

    public function stop(): void
    {
        if ($this->channels !== null) {
            $this->channels = null;
            $this->device->stop(AudioDirection::Input);
        }
    }
}
