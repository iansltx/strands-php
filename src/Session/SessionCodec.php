<?php

declare(strict_types=1);

namespace Strands\Session;

use Strands\Messages\ContentBlockFactory;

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

    /** @return array<string, mixed> */
    public static function decodeSavedJson(string $json): array
    {
        $raw = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (!$raw instanceof \stdClass) {
            throw new \UnexpectedValueException('A saved session payload must be a JSON object.');
        }

        return self::decodeJsonMap($raw);
    }

    /** @return array<string, mixed> */
    private static function decodeJsonMap(\stdClass $value): array
    {
        $data = get_object_vars($value);
        $isMessage = in_array($data['role'] ?? null, ['assistant', 'user'], true);
        $isToolResult = is_string($data['toolUseId'] ?? null) && in_array($data['status'] ?? null, ['success', 'error'], true);
        foreach ($data as $name => $item) {
            if ($name === 'content' && ($isMessage || $isToolResult) && is_array($item)) {
                $data[$name] = array_map(self::decodeContent(...), $item);
            } else {
                $data[$name] = self::decodeJsonValue($item);
            }
        }

        return $data;
    }

    private static function decodeContent(mixed $content): mixed
    {
        if ($content instanceof \stdClass) {
            $raw = get_object_vars($content);
            if (!ContentBlockFactory::recognizes($raw)) {
                return $raw;
            }
        }

        return self::decodeJsonValue($content);
    }

    private static function decodeJsonValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::decodeJsonValue(...), $value);
        }
        if (!$value instanceof \stdClass) {
            return $value;
        }
        if (($value->__bytes_encoded__ ?? false) === true && is_string($value->data ?? null)) {
            return self::decode(get_object_vars($value));
        }

        return self::decodeJsonMap($value);
    }
}
