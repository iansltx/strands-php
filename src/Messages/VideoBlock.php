<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class VideoBlock implements ContentBlock
{
    /** @param array{bytes?: string, location?: S3Location|array<string, mixed>} $source */
    public function __construct(public string $format, public array $source)
    {
        $keys = array_intersect(array_keys($source), ['bytes', 'location']);
        if (count($keys) !== 1) {
            throw new \InvalidArgumentException('Video source must include exactly one of bytes or location.');
        }
    }

    public function type(): string
    {
        return 'videoBlock';
    }

    /** @return array{video: array{format: string, source: array<string, mixed>}} */
    public function toArray(): array
    {
        $source = $this->source;
        if (($source['location'] ?? null) instanceof S3Location) {
            $source['location'] = $source['location']->toArray();
        }

        return ['video' => ['format' => $this->format, 'source' => $source]];
    }

    /** @return array{video: array{format: string, source: array<string, mixed>}} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{video: array{format: string, source: array<string, mixed>}} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['video']['format'], $data['video']['source']);
    }
}
