<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class AudioBlock implements ContentBlock
{
    /** @param array{bytes?: string, location?: S3Location|array<string, mixed>} $source */
    public function __construct(public string $format, public array $source)
    {
        $this->validateSource($source);
    }

    public function type(): string
    {
        return 'audioBlock';
    }

    /** @return array{audio: array{format: string, source: array<string, mixed>}} */
    public function toArray(): array
    {
        return ['audio' => ['format' => $this->format, 'source' => self::normalizeSource($this->source)]];
    }

    /** @return array{audio: array{format: string, source: array<string, mixed>}} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{audio: array{format: string, source: array<string, mixed>}} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['audio']['format'], $data['audio']['source']);
    }

    /** @param array<string, mixed> $source */
    private function validateSource(array $source): void
    {
        $keys = array_intersect(array_keys($source), ['bytes', 'location']);
        if (count($keys) !== 1) {
            throw new \InvalidArgumentException('Audio source must include exactly one of bytes or location.');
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
