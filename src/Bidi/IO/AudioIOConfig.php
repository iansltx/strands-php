<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Strands\Bidi\Models\AudioConfiguration;

final readonly class AudioIOConfig
{
    public ?AudioProcessorConfig $audioProcessor;

    public function __construct(
        bool|AudioProcessorConfig $audioProcessor = false,
        public ?ConsoleIO $console = null,
        public ?int $inputBufferSize = null,
        public ?int $outputBufferSize = null,
        public ?int $inputDeviceIndex = null,
        public ?int $outputDeviceIndex = null,
        public ?int $inputFramesPerBuffer = null,
        public ?int $outputFramesPerBuffer = null,
    ) {
        $this->audioProcessor = is_bool($audioProcessor) ? ($audioProcessor ? new AudioProcessorConfig() : null) : $audioProcessor;
        foreach ([$inputBufferSize, $outputBufferSize, $inputFramesPerBuffer, $outputFramesPerBuffer] as $limit) {
            if ($limit !== null && $limit < 1) {
                throw new \InvalidArgumentException('Audio buffer sizes and frame counts must be positive.');
            }
        }
        if (($inputDeviceIndex ?? 0) < 0 || ($outputDeviceIndex ?? 0) < 0) {
            throw new \InvalidArgumentException('Audio device indices must be nonnegative.');
        }
        if (
            $this->audioProcessor?->echoCancellation === true
            && (($inputBufferSize ?? 100) > 100 || $inputFramesPerBuffer !== null || $outputFramesPerBuffer !== null)
        ) {
            throw new \InvalidArgumentException('Echo cancellation uses automatic 10 ms frames and an input buffer of at most 100 chunks.');
        }
    }

    /** @internal */
    public function validate(AudioConfiguration $formats, AudioDirection $direction): void
    {
        $format = $direction === AudioDirection::Input ? $formats->input : $formats->output;
        if ($format->format !== 'pcm') {
            throw new \InvalidArgumentException('Device audio requires signed 16-bit PCM.');
        }
        if ($direction === AudioDirection::Input && $this->audioProcessor !== null) {
            if ($formats->input->channels !== 1) {
                throw new \InvalidArgumentException('Microphone audio processing requires mono input.');
            }
            if ($this->audioProcessor->echoCancellation && ($formats->output->format !== 'pcm' || $formats->output->channels !== 1)) {
                throw new \InvalidArgumentException('Echo cancellation requires matching mono PCM input and output.');
            }
        }
    }
}
