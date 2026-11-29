<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Models\AudioCapable;
use Strands\Bidi\Models\AudioConfiguration;

/** Opens a microphone and speaker for Bidi models, using PortAudio by default. */
final class AudioIO
{
    private readonly AudioDevice $device;
    private ?AudioInputStream $input = null;
    private ?AudioOutputStream $output = null;

    public function __construct(private readonly AudioIOConfig $config = new AudioIOConfig(), ?AudioDevice $device = null)
    {
        $this->device = $device ?? new PortAudioDevice();
    }

    public function input(): InputStream
    {
        return $this->input ??= new AudioInputStream($this->device, $this->config);
    }

    public function output(): OutputStream
    {
        return $this->output ??= new AudioOutputStream(
            $this->device,
            $this->config,
            ($this->config->console ?? new ConsoleIO(new ConsoleIOConfig(placeholder: 'Speak…', showText: false, showReasoning: false)))->output(),
        );
    }

    /** @internal */
    public static function formats(BidiAgent $agent, AudioIOConfig $config, AudioDirection $direction): AudioConfiguration
    {
        $model = $agent->model();
        if (!$model instanceof AudioCapable) {
            throw new \InvalidArgumentException('Device audio requires an audio-capable Bidi model.');
        }
        $formats = $model->audioConfiguration();
        $config->validate($formats, $direction);

        return $formats;
    }
}
