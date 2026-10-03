<?php

declare(strict_types=1);

namespace Strands\Storage;

final class StorageKey
{
    public static function normalize(string $key): string
    {
        $key = rtrim(self::prefix($key), '/');
        if ($key === '') {
            throw new StorageError('Storage key must not be empty.');
        }

        return $key;
    }

    public static function prefix(string $prefix): string
    {
        if (str_contains($prefix, '\\') || str_contains($prefix, "\0")) {
            throw new StorageError('Storage keys must not contain backslashes or null bytes.');
        }
        $prefix = ltrim(preg_replace('~/+~', '/', $prefix) ?? $prefix, '/');
        if (in_array('..', explode('/', $prefix), true) || in_array('.', explode('/', $prefix), true)) {
            throw new StorageError('Storage keys must not contain traversal segments.');
        }

        return $prefix;
    }
}
