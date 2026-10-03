<?php

declare(strict_types=1);

namespace Strands\ContextManager;

final class StashRefs
{
    private function __construct()
    {
    }

    /**
     * Format stash refs as a standalone bracket token for offload placeholders.
     *
     * Returns an empty string when refs is empty. With one ref returns
     * ' [ref: <ref>]'; with multiple returns ' [refs: <r1>, <r2>]'.
     * Note the leading space in non-empty returns.
     *
     * @param list<string> $refs
     */
    public static function formatStashRefs(array $refs): string
    {
        if ($refs === []) {
            return '';
        }
        if (count($refs) === 1) {
            return ' [ref: ' . $refs[0] . ']';
        }

        return ' [refs: ' . implode(', ', $refs) . ']';
    }
}
