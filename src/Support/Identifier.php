<?php

declare(strict_types=1);

namespace Strands\Support;

final class Identifier
{
    private static int $lastTimestamp = -1;
    private static int $counter = 0;

    public static function validate(string $id): string
    {
        if (trim($id) === '' || $id === '.' || $id === '..' || preg_match('/[\x00-\x1f\/\\\\]/', $id) === 1) {
            throw new \InvalidArgumentException('Identifier must be nonempty and contain no path separators or control characters.');
        }

        return $id;
    }

    public static function uuid7(): string
    {
        $timestamp = (int) floor(microtime(true) * 1000);
        if ($timestamp > self::$lastTimestamp) {
            self::$lastTimestamp = $timestamp;
            self::$counter = random_int(0, 2047);
        } elseif (++self::$counter > 4095) {
            self::$lastTimestamp++;
            self::$counter = random_int(0, 2047);
        }
        $time = str_pad(dechex(self::$lastTimestamp), 12, '0', STR_PAD_LEFT);
        $counter = '7' . str_pad(dechex(self::$counter), 3, '0', STR_PAD_LEFT);
        $random = random_bytes(8);
        $random[0] = chr((ord($random[0]) & 0x3f) | 0x80);
        $hex = bin2hex($random);

        return substr($time, 0, 8) . '-' . substr($time, 8) . '-' . $counter . '-' . substr($hex, 0, 4) . '-' . substr($hex, 4);
    }

    public static function isUuid7(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id) === 1;
    }
}
