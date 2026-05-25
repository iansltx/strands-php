<?php

declare(strict_types=1);

namespace Strands\Support;

final class Mime
{
    /** @var array<string, string> */
    private const FORMAT_TO_MIME = [
        'bmp' => 'image/bmp',
        'csv' => 'text/csv',
        'gif' => 'image/gif',
        'html' => 'text/html',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'json' => 'application/json',
        'md' => 'text/markdown',
        'mov' => 'video/quicktime',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'txt' => 'text/plain',
        'wav' => 'audio/wav',
        'webm' => 'video/webm',
        'webp' => 'image/webp',
        'xml' => 'application/xml',
    ];

    public static function toMimeType(string $format): string
    {
        $normalized = strtolower(ltrim($format, '.'));

        return self::FORMAT_TO_MIME[$normalized] ?? 'application/octet-stream';
    }

    public static function toMediaFormat(string $mimeType): string
    {
        $normalized = strtolower(trim(explode(';', $mimeType, 2)[0]));
        $format = array_search($normalized, self::FORMAT_TO_MIME, true);
        if (is_string($format)) {
            return $format === 'jpg' ? 'jpeg' : $format;
        }

        if (str_contains($normalized, '/')) {
            return strtolower(substr($normalized, (int) strrpos($normalized, '/') + 1));
        }

        return $normalized;
    }
}
