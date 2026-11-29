<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

use Strands\Messages\S3Location;

final readonly class AudioDelta implements \JsonSerializable
{
    /** @param array{bytes?: string, location?: S3Location|array<string, mixed>} $source */
    public function __construct(public string $format, public array $source)
    {
        Wire::literal($format, [
            'mp3', 'opus', 'wav', 'aac', 'flac', 'mp4', 'ogg', 'mkv',
            'mka', 'x-aac', 'm4a', 'mpeg', 'mpga', 'pcm', 'webm',
        ]);
        if (isset($source['bytes']) === isset($source['location'])) {
            throw new \InvalidArgumentException('An audio delta requires exactly one source.');
        }
    }

    /** @return array{audio_delta: array{format: string, source: array<string, mixed>}} */
    public function toArray(): array
    {
        $source = $this->source;
        if (($source['location'] ?? null) instanceof S3Location) {
            $source['location'] = $source['location']->toArray();
        }
        return ['audio_delta' => ['format' => $this->format, 'source' => $source]];
    }

    /** @return array{audio_delta: array{format: string, source: array<string, mixed>}} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $audio = Wire::map($data, 'audio_delta');
        $source = Wire::map($audio, 'source');
        if (array_key_exists('bytes', $source)) {
            Wire::string($source, 'bytes');
        }
        if (isset($source['location']) && !$source['location'] instanceof S3Location && !is_array($source['location'])) {
            throw new \InvalidArgumentException('location must be a source location.');
        }
        /** @var array{bytes?: string, location?: S3Location|array<string, mixed>} $source */
        return new self(Wire::string($audio, 'format'), $source);
    }
}
