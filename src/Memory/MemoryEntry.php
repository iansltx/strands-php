<?php

declare(strict_types=1);

namespace Strands\Memory;

final readonly class MemoryEntry implements \JsonSerializable
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(public string $content, public ?string $storeName = null, public ?array $metadata = null)
    {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $data = ['content' => $this->content];
        if ($this->storeName !== null) {
            $data['store_name'] = $this->storeName;
        }
        if ($this->metadata !== null) {
            $data['metadata'] = $this->metadata;
        }

        return $data;
    }
}
