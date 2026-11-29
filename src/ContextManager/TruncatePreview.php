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

    /** The fraction of the preview budget reserved for its beginning. */
    public function headShare(): float
    {
        return match ($this) {
            self::Head => 1.0,
            self::Tail => 0.0,
            self::HeadTail => 0.6,
        };
    }
}
