<?php

declare(strict_types=1);

namespace Strands\Support;

final class Base64
{
    public static function encode(string $bytes): string
    {
        return base64_encode($bytes);
    }

    public static function decode(string $encoded): string
    {
        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('Invalid base64 content.');
        }

        return $decoded;
    }
}
