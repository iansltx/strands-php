<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Support\Json;

final class ProviderStreamDecoder
{
    /**
     * @return list<array{event: string|null, data: string}>
     */
    public static function sseEvents(string $body): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $body);
        $frames = preg_split("/\n\n+/", trim($normalized));
        if ($frames === false) {
            return [];
        }

        $events = [];
        foreach ($frames as $frame) {
            $event = null;
            $dataLines = [];
            foreach (explode("\n", $frame) as $line) {
                $line = rtrim($line, "\n");
                if ($line === "" || str_starts_with($line, ":")) {
                    continue;
                }

                if (str_starts_with($line, "event:")) {
                    $event = trim(substr($line, 6));
                    continue;
                }

                if (str_starts_with($line, "data:")) {
                    $dataLines[] = ltrim(substr($line, 5), " ");
                    continue;
                }

                $dataLines[] = $line;
            }

            if ($dataLines !== []) {
                $events[] = [
                    "event" => $event,
                    "data" => implode("\n", $dataLines),
                ];
            }
        }

        return $events;
    }

    /**
     * One payload per line, including several `data:` events flushed together.
     *
     * @return list<string>
     */
    public static function sseDataLines(string $body): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $body);
        $payloads = [];
        foreach (explode("\n", $normalized) as $line) {
            $line = trim($line);
            if ($line === "" || str_starts_with($line, ":")) {
                continue;
            }

            if (str_starts_with($line, "data:")) {
                $payloads[] = trim(substr($line, 5));
                continue;
            }

            if (
                str_starts_with($line, "event:") ||
                str_starts_with($line, "id:") ||
                str_starts_with($line, "retry:")
            ) {
                continue;
            }

            $payloads[] = $line;
        }

        return $payloads;
    }

    public static function isSse(string $body): bool
    {
        $trimmed = ltrim($body);

        return str_starts_with($trimmed, "event:") ||
            str_starts_with($trimmed, "data:");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function jsonLines(string $body): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($body));
        if ($normalized === "") {
            return [];
        }

        $events = [];
        foreach (explode("\n", $normalized) as $line) {
            $line = trim($line);
            if ($line === "" || $line === "[DONE]") {
                continue;
            }

            $events[] = Json::decodeObject($line);
        }

        return $events;
    }

    public static function isSingleJsonDocument(string $body): bool
    {
        $trimmed = trim($body);
        if ($trimmed === "") {
            return false;
        }

        if (
            !str_starts_with($trimmed, "{") &&
            !str_starts_with($trimmed, "[")
        ) {
            return false;
        }

        try {
            json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return true;
    }
}
