<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Agent\CancellationSignal;
use Strands\Exceptions\ContextWindowOverflowException;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Support\Json;

/**
 * Decodes the AWS binary event stream framing used by streaming service responses.
 *
 * The JSON and SSE parsers cannot read these frames. Each message is a
 * length-prefixed prelude, typed headers, a payload, and CRC32 checksums.
 */
final class AwsEventStreamDecoder
{
    /** @var list<string> */
    private const OVERFLOW_MESSAGES = [
        "Input is too long for requested model",
        "input length and `max_tokens` exceed context limit",
        "too many total text bytes",
        "prompt is too long",
        "This model's maximum context length is",
    ];

    public static function shouldDecode(string $body, string $contentType = ""): bool
    {
        if (self::looksLike($body)) {
            return true;
        }

        $trimmed = ltrim($body);
        $textual = $trimmed === ""
            || str_starts_with($trimmed, "{")
            || str_starts_with($trimmed, "[")
            || str_starts_with($trimmed, "event:")
            || str_starts_with($trimmed, "data:");

        return str_contains(strtolower($contentType), "eventstream") && !$textual;
    }

    /**
     * @return list<string>
     */
    public static function bedrockEvents(string $body): array
    {
        return iterator_to_array(self::streamEvents($body), false);
    }

    /** @return \Generator<int, string> */
    public static function streamEvents(string $body): \Generator
    {
        $offset = 0;
        $length = strlen($body);
        while ($offset < $length) {
            $encoded = self::decodeEvent(self::frameAt($body, $offset));
            if ($encoded !== null) {
                yield $encoded;
            }
        }
    }

    /**
     * @param iterable<string> $chunks
     * @return \Generator<int, string>
     */
    public static function streamChunks(iterable $chunks, ?CancellationSignal $signal = null): \Generator
    {
        foreach (self::frames($chunks, $signal) as $frame) {
            $encoded = self::decodeEvent($frame);
            if ($encoded !== null) {
                yield $encoded;
            }
        }
    }

    /**
     * @param iterable<string> $chunks
     * @return \Generator<int, AwsEventStreamFrame>
     */
    public static function frames(iterable $chunks, ?CancellationSignal $signal = null): \Generator
    {
        $buffer = '';
        foreach ($chunks as $chunk) {
            $buffer .= $chunk;
            while (($frame = self::takeFrame($buffer)) !== null) {
                if ($signal?->isCancelled()) {
                    return;
                }
                yield $frame;
            }
        }
        if ($buffer !== '' && !$signal?->isCancelled()) {
            throw new ModelException(strlen($buffer) < 12 ? 'Truncated AWS event stream prelude.' : 'Truncated AWS event stream frame.');
        }
    }

    /** Consume one complete frame while retaining a partially received frame for the next read. */
    public static function takeFrame(string &$buffer): ?AwsEventStreamFrame
    {
        $offset = 0;
        $frame = self::frameAt($buffer, $offset, allowIncomplete: true);
        if ($frame !== null) {
            $buffer = substr($buffer, $offset);
        }

        return $frame;
    }

    private static function looksLike(string $body): bool
    {
        return self::hasPrelude($body) && self::uint32($body, 0) <= strlen($body);
    }

    /** A valid binary prelude is enough to identify the stream before the first payload arrives. */
    public static function hasPrelude(string $body): bool
    {
        if (strlen($body) < 12) {
            return false;
        }

        $total = self::uint32($body, 0);
        $headersLength = self::uint32($body, 4);
        if ($total < 16 || $headersLength > $total - 16) {
            return false;
        }

        return self::uint32($body, 8) === self::crc32(substr($body, 0, 8));
    }

    /** @return ($allowIncomplete is true ? AwsEventStreamFrame|null : AwsEventStreamFrame) */
    private static function frameAt(string $body, int &$offset, bool $allowIncomplete = false): ?AwsEventStreamFrame
    {
        $remaining = strlen($body) - $offset;
        if ($remaining < 12) {
            if ($allowIncomplete) {
                return null;
            }
            throw new ModelException("Truncated AWS event stream prelude.");
        }

        $total = self::uint32($body, $offset);
        $headersLength = self::uint32($body, $offset + 4);
        $preludeCrc = self::uint32($body, $offset + 8);
        if (
            $total < 16 || $headersLength > $total - 16 || $headersLength > AwsEventStreamFrame::MAX_HEADER_BYTES
            || $total - $headersLength - 16 > AwsEventStreamFrame::MAX_PAYLOAD_BYTES
        ) {
            throw new ModelException("Invalid AWS event stream frame length.");
        }
        if ($preludeCrc !== self::crc32(substr($body, $offset, 8))) {
            throw new ModelException("Invalid AWS event stream prelude checksum.");
        }
        if ($remaining < $total) {
            if ($allowIncomplete) {
                return null;
            }
            throw new ModelException("Truncated AWS event stream frame.");
        }

        $frame = substr($body, $offset, $total);
        $messageCrc = self::uint32($frame, $total - 4);
        if ($messageCrc !== self::crc32(substr($frame, 0, $total - 4))) {
            throw new ModelException("Invalid AWS event stream message checksum.");
        }

        $headers = self::headers(substr($frame, 12, $headersLength));
        $payload = substr($frame, 12 + $headersLength, $total - $headersLength - 16);
        $offset += $total;

        return new AwsEventStreamFrame($headers, $payload);
    }

    /**
     * @return array<string, bool|int|string>
     */
    private static function headers(string $blob): array
    {
        $headers = [];
        $offset = 0;
        $length = strlen($blob);
        while ($offset < $length) {
            $nameLength = ord($blob[$offset]);
            $offset++;
            if ($offset + $nameLength + 1 > $length) {
                throw new ModelException("Truncated AWS event stream header.");
            }
            $name = substr($blob, $offset, $nameLength);
            $offset += $nameLength;
            $type = ord($blob[$offset]);
            $offset++;
            $headers[$name] = self::headerValue($blob, $offset, $type, $length);
        }

        return $headers;
    }

    private static function headerValue(
        string $blob,
        int &$offset,
        int $type,
        int $length,
    ): bool|int|string {
        $available = $length - $offset;
        switch ($type) {
            case 0:
                return true;
            case 1:
                return false;
            case 2:
                self::requireBytes($available, 1);
                $value = ord($blob[$offset]);
                $offset++;

                return $value;
            case 3:
                self::requireBytes($available, 2);
                $value = self::uint16($blob, $offset);
                $offset += 2;

                return $value;
            case 4:
                self::requireBytes($available, 4);
                $value = self::uint32($blob, $offset);
                $offset += 4;

                return $value;
            case 5:
            case 8:
                self::requireBytes($available, 8);
                $value = self::uint64($blob, $offset);
                $offset += 8;

                return $value;
            case 6:
            case 7:
                self::requireBytes($available, 2);
                $size = self::uint16($blob, $offset);
                $offset += 2;
                self::requireBytes($length - $offset, $size);
                $value = substr($blob, $offset, $size);
                $offset += $size;

                return $value;
            case 9:
                self::requireBytes($available, 16);
                $value = substr($blob, $offset, 16);
                $offset += 16;

                return $value;
            default:
                throw new ModelException("Unsupported AWS event stream header type {$type}.");
        }
    }

    public static function decodeEvent(AwsEventStreamFrame $frame): ?string
    {
        $headers = $frame->headers;
        $payload = $frame->payload;
        $messageType = $headers[":message-type"] ?? "event";
        if ($messageType === "exception" || $messageType === "error") {
            self::throwServiceError($headers, $payload);
        }

        $eventType = $headers[":event-type"] ?? null;
        if (!is_string($eventType) || $eventType === "") {
            throw new ModelException("AWS event stream frame is missing :event-type.");
        }
        if ($eventType === "initial-response") {
            return null;
        }

        $decoded = $payload === "" ? [] : Json::decodeObject($payload);

        return Json::encode([$eventType => $decoded]);
    }

    /**
     * @param array<string, bool|int|string> $headers
     */
    private static function throwServiceError(array $headers, string $payload): never
    {
        $decoded = [];
        if ($payload !== "") {
            try {
                $decoded = Json::decodeObject($payload);
            } catch (\Throwable) {
                $decoded = [];
            }
        }
        $message = is_string($decoded["message"] ?? null)
            ? $decoded["message"]
            : ($payload !== "" ? $payload : "AWS event stream error.");
        foreach (self::OVERFLOW_MESSAGES as $needle) {
            if (str_contains($message, $needle)) {
                throw new ContextWindowOverflowException($message);
            }
        }

        $type = $headers[":exception-type"] ?? ($headers[":error-code"] ?? "error");
        $type = is_string($type) ? $type : "error";
        if (in_array(strtolower($type), ['throttlingexception', 'serviceunavailableexception'], true)) {
            throw new ModelThrottledError($type . ': ' . $message);
        }

        throw new ModelException($type . ": " . $message);
    }

    private static function requireBytes(int $available, int $needed): void
    {
        if ($available < $needed) {
            throw new ModelException("Truncated AWS event stream header.");
        }
    }

    private static function uint16(string $data, int $offset): int
    {
        $unpacked = unpack("n", substr($data, $offset, 2));
        if ($unpacked === false) {
            throw new ModelException("Truncated AWS event stream header.");
        }

        return $unpacked[1];
    }

    private static function uint32(string $data, int $offset): int
    {
        $unpacked = unpack("N", substr($data, $offset, 4));
        if ($unpacked === false) {
            throw new ModelException("Truncated AWS event stream frame.");
        }

        return $unpacked[1];
    }

    private static function uint64(string $data, int $offset): int
    {
        $unpacked = unpack("J", substr($data, $offset, 8));
        if ($unpacked === false) {
            throw new ModelException("Truncated AWS event stream header.");
        }

        return $unpacked[1];
    }

    private static function crc32(string $data): int
    {
        return crc32($data) & 0xffffffff;
    }
}
