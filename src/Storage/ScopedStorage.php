<?php

declare(strict_types=1);

namespace Strands\Storage;

/**
 * Native backend scoping for namespace-relative I/O, indexing and search.
 *
 * @internal Call namespace() instead to retain the NamespacedStorage caller-scope marker.
 */
interface ScopedStorage extends Storage
{
    public function scopedBackend(string $prefix): Storage;
}
