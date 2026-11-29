<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\Cancellation;
use Strands\Bidi\Models\AudioConfiguration;

/** Carries raw signed 16-bit PCM between a live device and the agent. */
interface AudioDevice
{
    public function start(AudioDirection $direction, AudioConfiguration $formats, AudioIOConfig $config): void;

    public function capture(Cancellation $cancellation): ?string;

    public function play(string $pcm, Cancellation $cancellation): void;

    public function clearPlayback(Cancellation $cancellation): void;

    public function stop(AudioDirection $direction): void;
}
