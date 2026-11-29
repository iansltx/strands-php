<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Exceptions\JsonValidationError;
use Strands\Exceptions\ModelException;
use Strands\Support\Json;

/** @internal Reassembles container events across arbitrary AWS PayloadPart and HTTP chunk boundaries. */
final class SageMakerResponseStream
{
    /**
     * @param iterable<AwsEventStreamFrame> $frames
     * @return iterable<string>
     */
    public static function payloads(iterable $frames): iterable
    {
        foreach ($frames as $frame) {
            $type = $frame->headers[':message-type'] ?? 'event';
            if ($type !== 'event') {
                AwsEventStreamDecoder::decodeEvent($frame);
                continue;
            }
            if (($frame->headers[':event-type'] ?? null) === 'PayloadPart') {
                yield $frame->payload;
            }
        }
    }

    /**
     * @param iterable<string> $chunks
     * @return iterable<array<string, mixed>>
     */
    public static function events(iterable $chunks): iterable
    {
        $buffer = '';
        foreach ($chunks as $chunk) {
            $buffer .= $chunk;
            $offset = 0;
            while (($newline = strpos($buffer, "\n", $offset)) !== false) {
                $line = trim(substr($buffer, $offset, $newline - $offset));
                $payload = self::data($line);
                if ($payload !== '') {
                    $event = self::decode($payload);
                    if ($event !== null) {
                        yield $event;
                    } elseif (!str_starts_with($line, 'data:')) {
                        // Bare JSON may have line breaks inside the document.
                        break;
                    }
                }
                $offset = $newline + 1;
            }
            $buffer = substr($buffer, $offset);
            if (strlen($buffer) > AwsEventStreamFrame::MAX_PAYLOAD_BYTES) {
                throw new ModelException('The SageMaker container event is too large.');
            }
            $payload = self::data(trim($buffer));
            if ($payload !== '' && ($event = self::decode($payload)) !== null) {
                yield $event;
                $buffer = '';
            }
        }
    }

    private static function data(string $line): string
    {
        if (str_starts_with($line, 'data:')) {
            $line = trim(substr($line, 5));
        }
        if ($line === '[DONE]' || preg_match('/^(?::|event:|id:|retry:)/', $line) === 1) {
            return '';
        }

        return $line;
    }

    /** @return array<string, mixed>|null */
    private static function decode(string $payload): ?array
    {
        try {
            return Json::decodeObject($payload);
        } catch (JsonValidationError) {
            return null;
        }
    }
}
