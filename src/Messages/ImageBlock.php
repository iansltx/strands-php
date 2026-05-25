<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class ImageBlock implements ContentBlock
{
    /** @param array{bytes?: string, url?: string, location?: S3Location|array<string, mixed>} $source */
    public function __construct(public string $format, public array $source)
    {
        $this->validateSource($source);
    }

    public function type(): string
    {
        return 'imageBlock';
    }

    /** @return array{image: array{format: string, source: array<string, mixed>}} */
    public function toArray(): array
    {
        return ['image' => ['format' => $this->format, 'source' => self::normalizeSource($this->source)]];
    }

    /** @return array{image: array{format: string, source: array<string, mixed>}} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{image: array{format: string, source: array<string, mixed>}} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['image']['format'], $data['image']['source']);
    }

    /** @param array<string, mixed> $source */
    private function validateSource(array $source): void
    {
        $keys = array_intersect(array_keys($source), ['bytes', 'url', 'location']);
        if (count($keys) !== 1) {
            throw new \InvalidArgumentException('Image source must include exactly one of bytes, url, or location.');
        }
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private static function normalizeSource(array $source): array
    {
        if (($source['location'] ?? null) instanceof S3Location) {
            $source['location'] = $source['location']->toArray();
        }

        return $source;
    }
}
