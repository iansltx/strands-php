<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Messages\ContentBlock;
use Strands\Messages\ContentBlockFactory;

final readonly class OffloadedContent implements \JsonSerializable
{
    public const DEFAULT_CONTENT_TYPE = "application/json";

    /** @param list<array<string, mixed>> $content */
    public function __construct(
        public string $reference,
        public string $status,
        public array $content,
        public string $contentType = self::DEFAULT_CONTENT_TYPE,
    ) {
        if ($this->reference === "") {
            throw new \InvalidArgumentException(
                "Offloaded reference cannot be empty.",
            );
        }

        if (!in_array($this->status, ["success", "error"], true)) {
            throw new \InvalidArgumentException(
                "Offloaded status must be success or error.",
            );
        }

        if ($this->contentType === "") {
            throw new \InvalidArgumentException(
                "Offloaded content type cannot be empty.",
            );
        }
    }

    /** @return list<ContentBlock> */
    public function blocks(): array
    {
        return array_map(
            static fn(
                array $block,
            ): ContentBlock => ContentBlockFactory::fromSavedArray($block),
            $this->content,
        );
    }

    /** @return array{reference: string, status: string, content: list<array<string, mixed>>, contentType: string, content_type: string} */
    public function jsonSerialize(): array
    {
        return [
            "reference" => $this->reference,
            "status" => $this->status,
            "content" => $this->content,
            "contentType" => $this->contentType,
            "content_type" => $this->contentType,
        ];
    }
}
