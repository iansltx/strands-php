<?php

declare(strict_types=1);

namespace Strands\Support;

use JsonException;
use Strands\Exceptions\JsonValidationError;
use Stringable;

final class Json
{
    public static function encode(mixed $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR |
                    JSON_UNESCAPED_SLASHES |
                    JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw new JsonValidationError(
                "Unable to encode value as JSON: " . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeObject(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JsonValidationError(
                "Unable to decode JSON object: " . $exception->getMessage(),
                0,
                $exception,
            );
        }

        if (!is_array($decoded)) {
            throw new JsonValidationError("JSON value must be an object.");
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public static function stringify(mixed $value): string
    {
        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_scalar($value) || $value === null) {
            return (string) $value;
        }

        return self::encode($value);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function omitNull(array $input): array
    {
        $output = [];
        foreach ($input as $key => $value) {
            if ($value !== null) {
                $output[$key] = $value;
            }
        }

        return $output;
    }
}
