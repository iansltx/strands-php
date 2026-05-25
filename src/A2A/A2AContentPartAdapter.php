<?php

declare(strict_types=1);

namespace Strands\A2A;

use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\S3Location;
use Strands\Messages\TextBlock;
use Strands\Messages\VideoBlock;

final class A2AContentPartAdapter
{
    /**
     * @param list<array<string, mixed>> $parts
     * @return list<ContentBlock>
     */
    public static function partsToContentBlocks(array $parts): array
    {
        $blocks = [];
        foreach ($parts as $part) {
            $block = self::partToContentBlock($part);
            if ($block instanceof ContentBlock) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * @param list<ContentBlock> $blocks
     * @return list<array<string, mixed>>
     */
    public static function contentBlocksToParts(array $blocks): array
    {
        $parts = [];
        foreach ($blocks as $block) {
            foreach (self::contentBlockToParts($block) as $part) {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    /** @param array<string, mixed> $part */
    private static function partToContentBlock(array $part): ?ContentBlock
    {
        $kind =
            isset($part["kind"]) && is_string($part["kind"])
                ? strtolower($part["kind"])
                : null;

        if ($kind === "text" || array_key_exists("text", $part)) {
            return new TextBlock((string) ($part["text"] ?? ""));
        }

        if (
            $kind === "data" ||
            array_key_exists("data", $part) ||
            array_key_exists("json", $part)
        ) {
            return new JsonBlock($part["data"] ?? ($part["json"] ?? null));
        }

        if ($kind === "file" || array_key_exists("file", $part)) {
            $file = $part["file"] ?? $part;
            if (is_array($file)) {
                /** @var array<string, mixed> $file */
                return self::filePartToContentBlock($file);
            }
        }

        if (isset($part["url"]) && is_string($part["url"])) {
            return new TextBlock($part["url"]);
        }

        return null;
    }

    /** @param array<string, mixed> $file */
    private static function filePartToContentBlock(array $file): ?ContentBlock
    {
        $mimeType =
            self::stringValue($file, "mimeType") ??
            self::stringValue($file, "mime_type");
        $fileType = self::fileType($mimeType);
        $format = self::formatFromMimeType($mimeType, $fileType);
        $name = self::documentName(
            self::stringValue($file, "name") ?? "document",
        );
        $bytes = self::stringValue($file, "bytes");
        if ($bytes !== null && $bytes !== "") {
            $decoded = base64_decode($bytes, true);
            if (!is_string($decoded)) {
                return null;
            }

            return match ($fileType) {
                "image" => new ImageBlock($format, ["bytes" => $decoded]),
                "video" => new VideoBlock($format, ["bytes" => $decoded]),
                default => new DocumentBlock($name, $format, [
                    "bytes" => $decoded,
                ]),
            };
        }

        $uri =
            self::stringValue($file, "uri") ?? self::stringValue($file, "url");
        if ($uri !== null && $uri !== "") {
            if ($fileType === "image") {
                return new ImageBlock($format, ["url" => $uri]);
            }

            return new TextBlock(
                sprintf("[File: %s (%s)]", $name !== "" ? $name : "file", $uri),
            );
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function contentBlockToParts(ContentBlock $block): array
    {
        if ($block instanceof TextBlock) {
            return [["kind" => "text", "text" => $block->text]];
        }

        if ($block instanceof JsonBlock) {
            return [["kind" => "data", "data" => $block->json]];
        }

        if ($block instanceof ImageBlock) {
            $file = self::sourceToFile($block->source);
            if ($file === null) {
                return [];
            }

            $file["mimeType"] = self::mimeTypeFromFormat(
                $block->format,
                "image",
            );

            return [["kind" => "file", "file" => $file]];
        }

        if ($block instanceof VideoBlock) {
            $file = self::sourceToFile($block->source);
            if ($file === null) {
                return [];
            }

            $file["mimeType"] = self::mimeTypeFromFormat(
                $block->format,
                "video",
            );

            return [["kind" => "file", "file" => $file]];
        }

        if ($block instanceof DocumentBlock) {
            if (
                isset($block->source["text"]) &&
                is_string($block->source["text"])
            ) {
                return [["kind" => "text", "text" => $block->source["text"]]];
            }

            if (
                isset($block->source["content"]) &&
                is_array($block->source["content"])
            ) {
                $text = self::textFromDocumentContent(
                    $block->source["content"],
                );
                if ($text !== "") {
                    return [["kind" => "text", "text" => $text]];
                }
            }

            $file = self::sourceToFile($block->source);
            if ($file === null) {
                return [];
            }

            $file["mimeType"] = self::mimeTypeFromFormat(
                $block->format,
                "document",
            );
            $file["name"] = $block->name;

            return [["kind" => "file", "file" => $file]];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>|null
     */
    private static function sourceToFile(array $source): ?array
    {
        if (isset($source["bytes"]) && is_string($source["bytes"])) {
            return ["bytes" => base64_encode($source["bytes"])];
        }

        if (isset($source["url"]) && is_string($source["url"])) {
            return ["uri" => $source["url"]];
        }

        $location = $source["location"] ?? null;
        if ($location instanceof S3Location) {
            return ["uri" => $location->uri];
        }

        if (is_array($location)) {
            $uri = $location["uri"] ?? null;
            if (is_string($uri) && $uri !== "") {
                return ["uri" => $uri];
            }
        }

        return null;
    }

    /** @param array<int|string, mixed> $content */
    private static function textFromDocumentContent(array $content): string
    {
        $chunks = [];
        foreach ($content as $item) {
            if (
                is_array($item) &&
                isset($item["text"]) &&
                is_string($item["text"])
            ) {
                $chunks[] = $item["text"];
            }
        }

        return implode("", $chunks);
    }

    /** @param array<string, mixed> $data */
    private static function stringValue(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private static function fileType(?string $mimeType): string
    {
        if ($mimeType === null || $mimeType === "") {
            return "document";
        }

        $lower = strtolower($mimeType);
        if (str_starts_with($lower, "image/")) {
            return "image";
        }

        if (str_starts_with($lower, "video/")) {
            return "video";
        }

        return "document";
    }

    private static function formatFromMimeType(
        ?string $mimeType,
        string $fileType,
    ): string {
        if ($mimeType === null || $mimeType === "") {
            return match ($fileType) {
                "image" => "png",
                "video" => "mp4",
                default => "txt",
            };
        }

        $lower = strtolower($mimeType);
        $known = [
            "image/jpeg" => "jpeg",
            "image/jpg" => "jpeg",
            "image/png" => "png",
            "image/gif" => "gif",
            "image/webp" => "webp",
            "image/tiff" => "tiff",
            "video/mp4" => "mp4",
            "video/mpeg" => "mpeg",
            "video/quicktime" => "mov",
            "video/webm" => "webm",
            "video/3gpp" => "three_gp",
            "video/3gpp2" => "three_gp",
            "application/pdf" => "pdf",
            "application/json" => "json",
            "application/xml" => "xml",
            "application/vnd.ms-excel" => "xls",
            "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" =>
                "xlsx",
            "application/msword" => "doc",
            "application/vnd.openxmlformats-officedocument.wordprocessingml.document" =>
                "docx",
            "application/octet-stream" => "octet-stream",
            "text/plain" => "txt",
            "text/markdown" => "md",
            "text/html" => "html",
            "text/csv" => "csv",
        ];

        if (isset($known[$lower])) {
            return $known[$lower];
        }

        if (str_contains($lower, "/")) {
            $format = substr($lower, (int) strrpos($lower, "/") + 1);
            return $format !== "" ? $format : "txt";
        }

        return "txt";
    }

    private static function mimeTypeFromFormat(
        string $format,
        string $fileType,
    ): string {
        $lower = strtolower($format);
        $known = [
            "jpg" => "image/jpeg",
            "jpeg" => "image/jpeg",
            "png" => "image/png",
            "gif" => "image/gif",
            "webp" => "image/webp",
            "tiff" => "image/tiff",
            "mp4" => "video/mp4",
            "mpeg" => "video/mpeg",
            "mov" => "video/quicktime",
            "webm" => "video/webm",
            "three_gp" => "video/3gpp",
            "pdf" => "application/pdf",
            "json" => "application/json",
            "xml" => "application/xml",
            "xls" => "application/vnd.ms-excel",
            "xlsx" =>
                "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
            "doc" => "application/msword",
            "docx" =>
                "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
            "octet-stream" => "application/octet-stream",
            "txt" => "text/plain",
            "text" => "text/plain",
            "md" => "text/markdown",
            "html" => "text/html",
            "csv" => "text/csv",
        ];

        if (isset($known[$lower])) {
            return $known[$lower];
        }

        return match ($fileType) {
            "image" => "image/" . $lower,
            "video" => "video/" . $lower,
            default => "application/" . $lower,
        };
    }

    private static function documentName(string $name): string
    {
        $trimmed = trim($name);
        if ($trimmed === "") {
            return "document";
        }

        $extensionAt = strrpos($trimmed, ".");
        if ($extensionAt === false || $extensionAt === 0) {
            return $trimmed;
        }

        return substr($trimmed, 0, $extensionAt);
    }
}
