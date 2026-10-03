<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

/**
 * Content-block kinds a MemoryMessageFilter can exclude. Mirrors the keys of
 * Strands' upstream ContentBlock shape (e.g. {"text": ...} -> "text").
 */
enum MemoryContentBlockType: string
{
    case Text = 'text';
    case ToolUse = 'toolUse';
    case ToolResult = 'toolResult';
    case Image = 'image';
    case Document = 'document';
    case ReasoningContent = 'reasoningContent';
    case Video = 'video';
    case GuardContent = 'guardContent';
    case CitationsContent = 'citationsContent';
    case CachePoint = 'cachePoint';
}
