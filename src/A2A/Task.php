<?php

declare(strict_types=1);

namespace Strands\A2A;

use Strands\Messages\ContentBlock;

final readonly class Task implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $metadata
     * @param list<ContentBlock> $content
     */
    public function __construct(
        public string $id,
        public string $input,
        public array $metadata = [],
        public array $content = [],
    ) {
        if ($id === "") {
            throw new \InvalidArgumentException(
                "A2A task id must be a non-empty string.",
            );
        }
    }

    /**
     * @param array<string, mixed> $metadata
     * @param list<ContentBlock> $content
     */
    public static function create(
        string $input,
        string $id,
        array $metadata = [],
        array $content = [],
    ): self {
        return new self($id, $input, $metadata, $content);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $data = [
            "id" => $this->id,
            "input" => $this->input,
            "metadata" => $this->metadata,
        ];

        if ($this->content !== []) {
            $data["content"] = array_map(
                static fn(ContentBlock $block): array => $block->toArray(),
                $this->content,
            );
        }

        return $data;
    }
}
