<?php

declare(strict_types=1);

namespace Strands\Support;

/**
 * RFC 4122 UUIDv5 (SHA-1, namespace + name) generator.
 *
 * Mirrors Python's `uuid.uuid5(NAMESPACE_OID, name)` so interrupt ids survive
 * cross-implementation round trips. Output is the canonical lowercase form.
 */
final class Uuid5
{
    /** The OID namespace UUID (uuid.NAMESPACE_OID). */
    public const NAMESPACE_OID = '6ba7b812-9dad-11d1-80b4-00c04fd430c8';

    private const HEX_NAMESPACE_PATTERN = '/^[0-9a-f]{32}$/D';

    public static function of(string $name): string
    {
        return self::with(self::NAMESPACE_OID, $name);
    }

    /**
     * @throws \InvalidArgumentException when the namespace is not a 32 hex digit UUID
     */
    public static function with(string $namespace, string $name): string
    {
        $namespaceHex = str_replace('-', '', strtolower($namespace));
        if (preg_match(self::HEX_NAMESPACE_PATTERN, $namespaceHex) !== 1) {
            throw new \InvalidArgumentException('Namespace must be a 32 hex digit UUID.');
        }

        $hash = sha1((string) hex2bin($namespaceHex) . $name, true);
        $hash[6] = chr((ord($hash[6]) & 0x0f) | 0x50);
        $hash[8] = chr((ord($hash[8]) & 0x3f) | 0x80);
        $hex = bin2hex($hash);

        return implode('-', [
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        ]);
    }
}
