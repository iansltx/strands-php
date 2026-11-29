<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class TokenDetails implements \JsonSerializable
{
    public function __construct(
        public ?int $text = null,
        public ?int $audio = null,
        public ?int $image = null,
        public ?int $video = null,
        public ?int $cacheRead = null,
        public ?int $reasoning = null,
    ) {
    }

    /** @return array<string, int> */
    public function toArray(): array
    {
        return array_filter([
            'text' => $this->text,
            'audio' => $this->audio,
            'image' => $this->image,
            'video' => $this->video,
            'cache_read' => $this->cacheRead,
            'reasoning' => $this->reasoning,
        ], static fn(?int $count): bool => $count !== null);
    }

    /** @return array<string, int> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $counts = [];
        foreach (['text', 'audio', 'image', 'video', 'cache_read', 'reasoning'] as $key) {
            $counts[] = array_key_exists($key, $data) ? Wire::int($data, $key) : null;
        }
        return new self(...$counts);
    }
}
