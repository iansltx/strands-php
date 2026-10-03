<?php

declare(strict_types=1);

namespace Strands\Session;

final class SessionCodec
{
    public static function encode(mixed $value, ?string $key = null): mixed
    {
        if (is_string($value) && ($key === 'bytes' || preg_match('//u', $value) !== 1)) {
            return ['__bytes_encoded__' => true, 'data' => base64_encode($value)];
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $name => $item) {
                $result[$name] = self::encode($item, is_string($name) ? $name : null);
            }
            return $result;
        }

        return $value;
    }

    public static function decode(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (($value['__bytes_encoded__'] ?? false) === true && is_string($value['data'] ?? null)) {
            $decoded = base64_decode($value['data'], true);
            if ($decoded === false) {
                throw new \InvalidArgumentException('Session contains invalid base64-encoded bytes.');
            }
            return $decoded;
        }

        return array_map(self::decode(...), $value);
    }
}
