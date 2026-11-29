<?php

declare(strict_types=1);

namespace Strands\Support;

/** @internal Incremental server-sent event framing shared by HTTP transports. */
final class ServerSentEvents
{
    public const int MAX_EVENT_BYTES = 64 * 1024 * 1024;

    /**
     * @param iterable<string> $chunks
     * @return \Generator<int, array{event: ?string, id: ?string, data: string}>
     */
    public static function events(iterable $chunks): \Generator
    {
        $event = null;
        $id = null;
        $data = [];
        $size = 0;
        $first = true;
        foreach (self::lines($chunks) as $line) {
            if ($first) {
                $first = false;
                if (str_starts_with($line, "\xef\xbb\xbf")) {
                    $line = substr($line, 3);
                }
            }
            if ($line === '') {
                if ($data !== []) {
                    yield ['event' => $event, 'id' => $id, 'data' => implode("\n", $data)];
                }
                $event = null;
                $data = [];
                $size = 0;
                continue;
            }
            [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
            $value = str_starts_with($value, ' ') ? substr($value, 1) : $value;
            switch ($field) {
                case 'data':
                    $size += strlen($value) + 1;
                    if ($size > self::MAX_EVENT_BYTES) {
                        throw new \UnexpectedValueException('Server-sent event is too large.');
                    }
                    $data[] = $value;
                    break;
                case 'event':
                    $event = $value;
                    break;
                case 'id':
                    if (!str_contains($value, "\0")) {
                        $id = $value;
                    }
                    break;
            }
        }
        if ($data !== []) {
            yield ['event' => $event, 'id' => $id, 'data' => implode("\n", $data)];
        }
    }

    /**
     * @param iterable<string> $chunks
     * @return \Generator<int, string>
     */
    private static function lines(iterable $chunks): \Generator
    {
        $line = '';
        $skipLineFeed = false;
        foreach ($chunks as $chunk) {
            if ($chunk === '') {
                continue;
            }
            $length = strlen($chunk);
            $offset = $skipLineFeed && $chunk[0] === "\n" ? 1 : 0;
            $skipLineFeed = false;
            while ($offset < $length) {
                $span = strcspn($chunk, "\n\r", $offset);
                $line .= substr($chunk, $offset, $span);
                $offset += $span;
                if (strlen($line) > self::MAX_EVENT_BYTES) {
                    throw new \UnexpectedValueException('Server-sent event line is too large.');
                }
                if ($offset === $length) {
                    continue;
                }
                if ($chunk[$offset++] === "\r") {
                    if ($offset === $length) {
                        $skipLineFeed = true;
                    } elseif ($chunk[$offset] === "\n") {
                        $offset++;
                    }
                }
                yield $line;
                $line = '';
            }
        }
        if ($line !== '') {
            yield $line;
        }
    }
}
