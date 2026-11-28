<?php

declare(strict_types=1);

namespace Strands\Support;

final class Media
{
    /** @var array<string, string> */
    private const FORMAT_TO_MIME = [
        "png" => "image/png",
        "jpg" => "image/jpeg",
        "jpeg" => "image/jpeg",
        "gif" => "image/gif",
        "webp" => "image/webp",
        "mkv" => "video/x-matroska",
        "mov" => "video/quicktime",
        "mp4" => "video/mp4",
        "webm" => "video/webm",
        "flv" => "video/x-flv",
        "mpeg" => "video/mpeg",
        "mpg" => "video/mpeg",
        "wmv" => "video/x-ms-wmv",
        "3gp" => "video/3gpp",
        "three_gp" => "video/3gpp",
        "pdf" => "application/pdf",
        "csv" => "text/csv",
        "doc" => "application/msword",
        "docx" => "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
        "xls" => "application/vnd.ms-excel",
        "xlsx" => "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        "html" => "text/html",
        "txt" => "text/plain",
        "md" => "text/markdown",
        "json" => "application/json",
        "xml" => "application/xml",
    ];

    /** @var array<string, string> */
    private const MIME_TO_FORMAT = [
        "image/png" => "png",
        "image/jpeg" => "jpeg",
        "image/gif" => "gif",
        "image/webp" => "webp",
        "video/x-matroska" => "mkv",
        "video/quicktime" => "mov",
        "video/mp4" => "mp4",
        "video/webm" => "webm",
        "video/x-flv" => "flv",
        "video/mpeg" => "mpeg",
        "video/x-ms-wmv" => "wmv",
        "video/3gpp" => "3gp",
        "application/pdf" => "pdf",
        "text/csv" => "csv",
        "application/msword" => "doc",
        "application/vnd.openxmlformats-officedocument.wordprocessingml.document" => "docx",
        "application/vnd.ms-excel" => "xls",
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" => "xlsx",
        "text/html" => "html",
        "text/plain" => "txt",
        "text/markdown" => "md",
        "application/json" => "json",
        "application/xml" => "xml",
    ];

    public static function toMimeType(string $format): ?string
    {
        return self::FORMAT_TO_MIME[strtolower($format)] ?? null;
    }

    public static function mimeTypeForFormat(
        string $format,
        string $fallback = "application/octet-stream",
    ): string {
        return self::toMimeType($format) ?? $fallback;
    }

    public static function toMediaFormat(string $mimeType): ?string
    {
        return self::MIME_TO_FORMAT[strtolower($mimeType)] ?? null;
    }

    public static function encodeBase64(string $bytes): string
    {
        return base64_encode($bytes);
    }

    public static function decodeBase64(string $encoded): string
    {
        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            throw new \InvalidArgumentException("Invalid base64 payload.");
        }

        return $decoded;
    }

    public static function dataUrl(string $bytes, string $mimeType): string
    {
        return sprintf("data:%s;base64,%s", $mimeType, self::encodeBase64($bytes));
    }
}
