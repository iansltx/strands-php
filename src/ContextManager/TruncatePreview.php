<?php

declare(strict_types=1);

namespace Strands\ContextManager;

/**
 * Which portion of the text to keep as a truncated preview. Mirrors the
 * upstream string literals ("head", "tail", "head_tail").
 */
enum TruncatePreview: string
{
    case Head = 'head';
    case Tail = 'tail';
    case HeadTail = 'head_tail';
}
