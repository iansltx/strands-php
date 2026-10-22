<?php

declare(strict_types=1);

namespace Strands\Sandbox\Internal;

/** @internal Incremental UTF-8 decoding without requiring mbstring or iconv. */
final class Utf8Decoder
{
    private string $pending = '';

    public function decode(string $bytes, bool $final = false): string
    {
        $bytes = $this->pending . $bytes;
        $this->pending = '';
        if (preg_match('//u', $bytes) === 1) {
            return $bytes;
        }
        $result = '';
        $length = strlen($bytes);
        for ($i = 0; $i < $length;) {
            $first = ord($bytes[$i]);
            if ($first < 0x80) {
                $result .= $bytes[$i++];
                continue;
            }
            $width = match (true) {
                $first >= 0xc2 && $first <= 0xdf => 2,
                $first >= 0xe0 && $first <= 0xef => 3,
                $first >= 0xf0 && $first <= 0xf4 => 4,
                default => 0,
            };
            if ($width === 0) {
                $result .= "\u{FFFD}";
                $i++;
                continue;
            }
            $matched = 1;
            while ($matched < $width && $i + $matched < $length) {
                $next = ord($bytes[$i + $matched]);
                $minimum = 0x80;
                $maximum = 0xbf;
                if ($matched === 1) {
                    $minimum = match ($first) {
                        0xe0 => 0xa0,
                        0xf0 => 0x90,
                        default => $minimum,
                    };
                    $maximum = match ($first) {
                        0xed => 0x9f,
                        0xf4 => 0x8f,
                        default => $maximum,
                    };
                }
                if ($next < $minimum || $next > $maximum) {
                    break;
                }
                $matched++;
            }
            if ($matched === $width) {
                $result .= substr($bytes, $i, $width);
            } elseif ($i + $matched === $length && !$final) {
                $this->pending = substr($bytes, $i);
                break;
            } else {
                $result .= "\u{FFFD}";
            }
            $i += $matched;
        }

        return $result;
    }
}
