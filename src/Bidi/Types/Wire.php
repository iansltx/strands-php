<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

/** @internal Typed reads at the array boundary; never coerce counters or booleans. */
final class Wire
{
    /** @param array<string, mixed> $data */
    public static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new \InvalidArgumentException("$key must be a string.");
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function int(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (!is_int($value)) {
            throw new \InvalidArgumentException("$key must be an integer.");
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function bool(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;
        if (!is_bool($value)) {
            throw new \InvalidArgumentException("$key must be a boolean.");
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function float(array $data, string $key): float
    {
        $value = $data[$key] ?? null;
        if (!is_float($value) && !is_int($value)) {
            throw new \InvalidArgumentException("$key must be a number.");
        }
        return (float) $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function map(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new \InvalidArgumentException("$key must be a map.");
        }
        foreach (array_keys($value) as $name) {
            if (!is_string($name)) {
                throw new \InvalidArgumentException("$key must have string keys.");
            }
        }
        return $value;
    }

    /** @param list<string|int> $allowed */
    public static function literal(string|int $value, array $allowed): void
    {
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported literal: ' . $value);
        }
    }

    public static function role(mixed $role): string
    {
        $normalized = is_string($role) ? strtolower(trim($role)) : null;
        return in_array($normalized, ['user', 'assistant'], true) ? $normalized : 'user';
    }

    /**
     * Unknown configuration keys are warnings, not fatal validation errors upstream.
     * @param array<string, mixed> $data
     * @param list<string> $allowed
     */
    public static function warnUnknown(array $data, array $allowed): void
    {
        foreach (array_diff(array_keys($data), $allowed) as $key) {
            trigger_error('Unknown configuration parameter: ' . $key, E_USER_WARNING);
        }
    }
}
