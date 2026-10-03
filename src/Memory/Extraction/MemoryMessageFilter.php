<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

/**
 * Filters content blocks out of messages before extraction.
 *
 * Blocks whose kind is in $exclude are stripped; a message left with no content
 * is dropped.
 */
final readonly class MemoryMessageFilter
{
    /**
     * @param list<MemoryContentBlockType> $exclude
     */
    public function __construct(public array $exclude = [])
    {
    }

    /**
     * The default filter: drop tool-call traffic, keep everything else.
     */
    public static function default(): self
    {
        return new self([MemoryContentBlockType::ToolUse, MemoryContentBlockType::ToolResult]);
    }
}
