<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

interface OffloadedContentStore
{
    /** @param list<array<string, mixed>> $content */
    public function put(
        string $status,
        array $content,
        string $contentType = OffloadedContent::DEFAULT_CONTENT_TYPE,
    ): string;

    public function get(string $reference): ?OffloadedContent;

    public function remove(string $reference): void;
}
