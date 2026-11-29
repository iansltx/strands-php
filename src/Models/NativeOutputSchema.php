<?php

/**
 * Derived from strands-py/src/strands/models/_native_output.py (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Models;

use Strands\Support\Json;

/** @internal Maps schemas to the grammar accepted by Claude and Bedrock native output. */
final class NativeOutputSchema
{
    private const array STRING_FORMATS = ['date-time', 'time', 'date', 'duration', 'email', 'hostname', 'uri', 'ipv4', 'ipv6', 'uuid'];

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    public static function convert(array $schema, int $depth = 0): ?array
    {
        if (
            $depth >= 64 || array_key_exists('prefixItems', $schema) || array_key_exists('patternProperties', $schema)
            || !in_array($schema['additionalProperties'] ?? false, [false, null], true)
            || !self::hasValueConstraints($schema)
        ) {
            return null;
        }
        $output = [];
        foreach ($schema as $key => $value) {
            if (in_array($key, ['$defs', 'definitions', 'properties', 'anyOf', 'oneOf', 'allOf', 'items'], true)) {
                $children = self::convertChildren($key, $value, $depth + 1);
                if ($children === null) {
                    return null;
                }
                $output[$key === 'oneOf' ? 'anyOf' : $key] = $children;
                unset($schema[$key]);
            }
        }
        if (isset($schema['$ref'])) {
            return $output + ['$ref' => $schema['$ref']];
        }
        foreach (['type', 'title', 'description', 'required', 'enum', 'const'] as $key) {
            if (array_key_exists($key, $schema)) {
                $output[$key] = $schema[$key];
                unset($schema[$key]);
            }
        }
        $type = $output['type'] ?? null;
        if ($type === 'object' || (is_array($type) && in_array('object', $type, true))) {
            $output['properties'] ??= new \stdClass();
            $output['additionalProperties'] = false;
            unset($schema['additionalProperties']);
        }
        if (in_array($schema['format'] ?? null, self::STRING_FORMATS, true)) {
            $output['format'] = $schema['format'];
            unset($schema['format']);
        }
        if (in_array($schema['minItems'] ?? null, [0, 1], true)) {
            $output['minItems'] = $schema['minItems'];
            unset($schema['minItems']);
        }
        if ($schema !== []) {
            $description = $output['description'] ?? '';
            $output['description'] = (is_string($description) && $description !== '' ? $description . "\n\n" : '') . Json::encode($schema);
        }

        return $output;
    }

    /** @param array<string, mixed> $schema */
    private static function hasValueConstraints(array $schema): bool
    {
        $literal = static fn (mixed $value): bool => is_scalar($value) || $value === null;
        if (array_key_exists('const', $schema) && !$literal($schema['const'])) {
            return false;
        }
        if (isset($schema['enum']) && (!is_array($schema['enum']) || $schema['enum'] === [] || !array_all($schema['enum'], $literal))) {
            return false;
        }

        return array_intersect(array_keys($schema), ['type', 'anyOf', 'oneOf', 'allOf', '$ref', 'enum', 'const']) !== [];
    }

    /** @return array<array-key, mixed>|\stdClass|null */
    private static function convertChildren(string $key, mixed $value, int $depth): array|\stdClass|null
    {
        if (!is_array($value)) {
            return null;
        }
        if ($key === 'items') {
            return self::convert($value, $depth);
        }
        $children = [];
        foreach ($value as $name => $schema) {
            $converted = is_array($schema) ? self::convert($schema, $depth) : null;
            if ($converted === null) {
                return null;
            }
            $children[$name] = $converted;
        }

        return $children === [] && in_array($key, ['$defs', 'definitions', 'properties'], true) ? new \stdClass() : $children;
    }
}
