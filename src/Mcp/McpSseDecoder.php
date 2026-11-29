<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** @internal Incremental framing for both MCP HTTP transports. */
final class McpSseDecoder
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
                        throw new \UnexpectedValueException('MCP SSE event is too large.');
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
        $buffer = '';
        foreach ($chunks as $chunk) {
            $buffer .= $chunk;
            while ($buffer !== '') {
                $end = strcspn($buffer, "\n\r");
                $length = strlen($buffer);
                if ($end > self::MAX_EVENT_BYTES) {
                    throw new \UnexpectedValueException('MCP SSE line is too large.');
                }
                if ($end === $length || ($end === $length - 1 && $buffer[$end] === "\r")) {
                    break;
                }
                yield substr($buffer, 0, $end);
                $separator = substr($buffer, $end, 2) === "\r\n" ? 2 : 1;
                $buffer = substr($buffer, $end + $separator);
            }
        }
        if ($buffer !== '') {
            yield rtrim($buffer, "\r");
        }
    }
}
