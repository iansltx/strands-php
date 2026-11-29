<?php

declare(strict_types=1);

namespace Strands\Models;

/** @internal Encodes Smithy event stream message framing and the header types used by SigV4. */
final class AwsEventStreamEncoder
{
    public static function frame(string $encodedHeaders, string $payload): string
    {
        $headerLength = strlen($encodedHeaders);
        $payloadLength = strlen($payload);
        if ($headerLength > AwsEventStreamFrame::MAX_HEADER_BYTES || $payloadLength > AwsEventStreamFrame::MAX_PAYLOAD_BYTES) {
            throw new \InvalidArgumentException('AWS event stream frame exceeds the protocol size limit.');
        }
        $prelude = pack('NN', 16 + $headerLength + $payloadLength, $headerLength);
        $body = $prelude . pack('N', crc32($prelude)) . $encodedHeaders . $payload;

        return $body . pack('N', crc32($body));
    }

    public static function textHeader(string $name, string $value): string
    {
        return self::valueHeader($name, 7, $value);
    }

    public static function binaryHeader(string $name, string $value): string
    {
        return self::valueHeader($name, 6, $value);
    }

    public static function timestampHeader(string $name, int $milliseconds): string
    {
        return self::headerName($name) . pack('CJ', 8, $milliseconds);
    }

    private static function valueHeader(string $name, int $type, string $value): string
    {
        $length = strlen($value);
        if ($length > 32_767) {
            throw new \InvalidArgumentException('AWS event stream header value exceeds the protocol size limit.');
        }

        return self::headerName($name) . pack('Cn', $type, $length) . $value;
    }

    private static function headerName(string $name): string
    {
        $length = strlen($name);
        if ($length === 0 || $length > 255) {
            throw new \InvalidArgumentException('Invalid AWS event stream header name length.');
        }

        return chr($length) . $name;
    }
}
