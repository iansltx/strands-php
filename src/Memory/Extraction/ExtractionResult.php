<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

/**
 * A discrete entry produced by an Extractor, ready to write via add.
 *
 * @param array<string, mixed>|null $metadata
 */
final readonly class ExtractionResult
{
    /**
     * @param array<string, mixed>|null $metadata
     */
    public function __construct(public string $content, public ?array $metadata = null)
    {
    }
}
