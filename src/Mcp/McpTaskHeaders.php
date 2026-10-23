<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** SEP-2663 routing header encoding and atomic schema declaration validation. */
final class McpTaskHeaders
{
    public static function encode(string $value): string
    {
        if (
            $value === trim($value) &&
            !(str_starts_with($value, '=?base64?') && str_ends_with($value, '?=')) &&
            preg_match('/^[\t\x20-\x7e]+$/D', $value) === 1
        ) {
            return $value;
        }
        return '=?base64?' . base64_encode($value) . '?=';
    }

    /**
     * @param array<string, mixed>|null $schema
     * @param array<string, mixed> $arguments
     * @return array<string, string>
     */
    public static function parameters(?array $schema, array $arguments): array
    {
        if ($schema === null) {
            return [];
        }
        $declarations = [];
        $seen = [];
        if (!self::scan($schema, [], true, $declarations, $seen)) {
            return [];
        }
        $headers = [];
        foreach ($declarations as $declaration) {
            $value = $arguments;
            foreach ($declaration['path'] as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            if (is_bool($value)) {
                $text = $value ? 'true' : 'false';
            } elseif (is_string($value)) {
                $text = $value;
            } elseif ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
                if (floor((float) $value) === (float) $value && abs($value) > 9_007_199_254_740_991) {
                    continue;
                }
                $text = self::numberText($value);
            } else {
                continue;
            }
            $headers['Mcp-Param-' . $declaration['header']] = self::encode($text);
        }
        return $headers;
    }

    private static function numberText(int|float $value): string
    {
        if ($value == 0) {
            return '0';
        }
        $text = \Strands\Support\Json::encode($value);
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?e([+-]?\d+)$/iD', $text, $parts) !== 1) {
            return $text;
        }
        $exponent = (int) $parts[4];
        $fraction = $parts[3];
        if ($exponent >= -6 && $exponent < 21) {
            $digits = $parts[2] . $fraction;
            $point = strlen($parts[2]) + $exponent;
            if ($point <= 0) {
                return $parts[1] . '0.' . str_repeat('0', -$point) . rtrim($digits, '0');
            }
            if ($point >= strlen($digits)) {
                return $parts[1] . $digits . str_repeat('0', $point - strlen($digits));
            }
            return $parts[1] . substr($digits, 0, $point) . '.' . rtrim(substr($digits, $point), '0');
        }
        $mantissa = $parts[1] . $parts[2] . ($fraction === '' || $fraction === '0' ? '' : '.' . $fraction);
        return $mantissa . 'e' . ($exponent >= 0 ? '+' : '') . $exponent;
    }

    /**
     * @param array<mixed> $node
     * @param list<string> $path
     * @param list<array{header: string, path: list<string>}> $declarations
     * @param array<string, true> $seen
     */
    private static function scan(array $node, array $path, bool $reachable, array &$declarations, array &$seen): bool
    {
        if (array_key_exists('x-mcp-header', $node)) {
            $name = $node['x-mcp-header'];
            if (
                !$reachable || $path === [] || !is_string($name) ||
                preg_match('/^[!#$%&\x27*+\-.^_`|~0-9A-Za-z]+$/D', $name) !== 1 ||
                !in_array($node['type'] ?? null, ['string', 'integer', 'boolean', 'number'], true) ||
                isset($seen[strtolower($name)])
            ) {
                return false;
            }
            $seen[strtolower($name)] = true;
            $declarations[] = ['header' => $name, 'path' => $path];
        }
        $properties = $node['properties'] ?? [];
        if (is_array($properties)) {
            foreach ($properties as $key => $child) {
                if (is_array($child) && !self::scan($child, [...$path, (string) $key], $reachable, $declarations, $seen)) {
                    return false;
                }
            }
        }
        foreach (
            [
            'items', 'prefixItems', 'contains', 'additionalProperties', 'unevaluatedProperties',
            'unevaluatedItems', 'propertyNames', 'patternProperties', 'dependentSchemas', 'oneOf',
            'anyOf', 'allOf', 'not', 'if', 'then', 'else', '$defs', 'definitions',
            ] as $keyword
        ) {
            $subschema = $node[$keyword] ?? null;
            if (!is_array($subschema)) {
                continue;
            }
            $branches = array_is_list($subschema) || in_array($keyword, ['patternProperties', 'dependentSchemas', '$defs', 'definitions'], true)
                ? array_values($subschema) : [$subschema];
            foreach ($branches as $branch) {
                if (is_array($branch) && !self::scan($branch, $path, false, $declarations, $seen)) {
                    return false;
                }
            }
        }
        return true;
    }
}
