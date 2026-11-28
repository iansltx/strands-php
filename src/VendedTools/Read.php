<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Sandbox\Sandbox;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class Read
{
    public const string DESCRIPTION = 'Read a file. Text returns numbered lines for path:line citations. Files must use absolute paths.';

    /** @var array<string, string> */
    private const array IMAGE_SIGNATURES = [
        "\x89PNG\r\n\x1a\n" => 'png',
        "\xff\xd8\xff" => 'jpeg',
        'GIF87a' => 'gif',
        'GIF89a' => 'gif',
    ];
    private const string OFFICE_LEGACY = "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1";
    private const string OFFICE_ZIP = "PK\x03\x04";

    /** @var array<string, string> */
    private const array DOCUMENT_SIGNATURES = [
        'pdf' => '%PDF-',
        'doc' => self::OFFICE_LEGACY,
        'xls' => self::OFFICE_LEGACY,
        'docx' => self::OFFICE_ZIP,
        'xlsx' => self::OFFICE_ZIP,
    ];

    public static function create(
        bool $media = true,
        ?Sandbox $sandbox = null,
        string $name = 'read',
        ?string $description = null,
        int $maxBytes = 1_048_576,
        int $maxMediaBytes = 10_485_760,
    ): FunctionTool {
        if ($maxBytes < 1 || $maxMediaBytes < 1) {
            throw new \InvalidArgumentException('Read limits must be positive.');
        }
        $description ??= self::DESCRIPTION . ($media ? ' Supported images and binary documents return viewable media.' : '');

        return FunctionTool::fromCallable(static function (
            string $path,
            ToolContext $context,
            ?int $offset = null,
            ?int $limit = null,
        ) use (
            $media,
            $sandbox,
            $maxBytes,
            $maxMediaBytes,
        ): string|ImageBlock|DocumentBlock {
            FileToolPath::validate($path);
            if (($offset ?? 1) < 1 || ($limit ?? 1) < 1) {
                throw new \InvalidArgumentException('Offset and limit must be positive integers.');
            }
            $active = $sandbox ?? $context->agent->sandbox();
            $basename = FileToolPath::basename($path);
            $format = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
            if (in_array($format, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) || isset(self::DOCUMENT_SIGNATURES[$format])) {
                return self::media($active->readFile($path), $path, $basename, $format, $media, $maxMediaBytes);
            }

            $content = $active->readText($path);
            FileToolPath::requireUtf8($content, $path);

            return self::lines($content, $path, $offset ?? 1, $limit ?? 2000, $maxBytes);
        }, $name, $description);
    }

    private static function lines(string $content, string $path, int $offset, int $limit, int $maxBytes): string
    {
        $lines = explode("\n", $content);
        $window = array_slice($lines, $offset - 1, $limit);
        $count = count($lines);
        if ($window === []) {
            return sprintf('[File has %d lines; offset %d is past the end.]', $count, $offset);
        }
        $size = strlen(implode("\n", $window));
        if ($size > $maxBytes) {
            throw new \RuntimeException(sprintf(
                'Read window from %s is %d bytes, exceeding the %d-byte limit. Use offset and limit to read a smaller slice.',
                $path,
                $size,
                $maxBytes,
            ));
        }

        $display = [];
        foreach ($window as $index => $line) {
            $display[] = sprintf("%6d\t%s", $index + $offset, $line);
        }
        $end = $offset - 1 + count($window);
        if ($offset > 1 || $end < $count) {
            $display[] = sprintf('[Showing lines %d-%d of %d. Use offset/limit to read more.]', $offset, $end, $count);
        }

        return implode("\n", $display);
    }

    private static function media(
        string $bytes,
        string $path,
        string $basename,
        string $extension,
        bool $enabled,
        int $maxBytes,
    ): string|ImageBlock|DocumentBlock {
        $signature = self::DOCUMENT_SIGNATURES[$extension] ?? null;
        $kind = $signature === null ? 'Image' : 'Document';
        $format = $signature === null
            ? self::imageFormat($bytes)
            : (str_starts_with($bytes, $signature) ? $extension : null);
        if ($format === null) {
            throw new \InvalidArgumentException(sprintf('%s does not contain a valid %s.', $path, strtolower($kind)));
        }
        $size = strlen($bytes);
        if (!$enabled) {
            return sprintf('[%s file: %s (%s, %d bytes). This model cannot view %s files.]', $kind, $path, $format, $size, strtolower($kind));
        }
        if ($size > $maxBytes) {
            throw new \RuntimeException(sprintf('%s is %d bytes, exceeding the %d-byte media limit.', $path, $size, $maxBytes));
        }
        if ($signature === null) {
            return new ImageBlock($format, ['bytes' => $bytes]);
        }
        $name = preg_replace('/[^a-zA-Z0-9 \-()\[\]]+/', ' ', $basename) ?? '';
        $name = trim(preg_replace('/ +/', ' ', $name) ?? '');

        return new DocumentBlock($name === '' ? 'document' : $name, $format, ['bytes' => $bytes]);
    }

    private static function imageFormat(string $bytes): ?string
    {
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'webp';
        }
        foreach (self::IMAGE_SIGNATURES as $signature => $format) {
            if (str_starts_with($bytes, $signature)) {
                return $format;
            }
        }

        return null;
    }
}
