<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

final class InMemoryOffloadedContentStore implements OffloadedContentStore
{
    /** @var array<string, OffloadedContent> */
    private array $items = [];

    /** @param list<array<string, mixed>> $content */
    public function put(
        string $status,
        array $content,
        string $contentType = OffloadedContent::DEFAULT_CONTENT_TYPE,
    ): string {
        $reference = bin2hex(random_bytes(8));
        $this->items[$reference] = new OffloadedContent(
            reference: $reference,
            status: $status,
            content: $content,
            contentType: $contentType,
        );

        return $reference;
    }

    public function get(string $reference): ?OffloadedContent
    {
        return $this->items[$reference] ?? null;
    }

    public function remove(string $reference): void
    {
        unset($this->items[$reference]);
    }

    public function clear(): void
    {
        $this->items = [];
    }
}
