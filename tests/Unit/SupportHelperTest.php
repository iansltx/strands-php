<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Exceptions\JsonValidationError;
use Strands\Support\Base64;
use Strands\Support\Json;
use Strands\Support\Media;
use Strands\Support\Mime;
use Strands\Tests\Fixtures\Support\StringableValue;

final class SupportHelperTest extends TestCase
{
    public function testJsonEncodeDecodeStringifyAndOmitNull(): void
    {
        self::assertSame(
            '{"url":"https://example.test/π","ok":true}',
            Json::encode(["url" => "https://example.test/π", "ok" => true]),
        );
        self::assertSame(["ok" => true], Json::decodeObject('{"ok":true}'));
        self::assertSame(
            "stringable",
            Json::stringify(new StringableValue("stringable")),
        );
        self::assertSame("12", Json::stringify(12));
        self::assertSame("", Json::stringify(null));
        self::assertSame(
            '{"nested":{"ok":true}}',
            Json::stringify(["nested" => ["ok" => true]]),
        );
        self::assertSame(
            ["keep" => false, "zero" => 0],
            Json::omitNull([
                "drop" => null,
                "keep" => false,
                "zero" => 0,
            ]),
        );
    }

    public function testJsonDecodeObjectRejectsInvalidJsonAndNonObjects(): void
    {
        try {
            Json::decodeObject("{invalid");
            self::fail("Expected invalid JSON to throw.");
        } catch (JsonValidationError $exception) {
            self::assertStringContainsString(
                "Unable to decode JSON object",
                $exception->getMessage(),
            );
        }

        $this->expectException(JsonValidationError::class);
        $this->expectExceptionMessage("JSON value must be an object.");

        Json::decodeObject('"scalar"');
    }

    public function testJsonEncodeWrapsUnsupportedValues(): void
    {
        $resource = fopen("php://memory", "r");
        self::assertIsResource($resource);

        try {
            $this->expectException(JsonValidationError::class);
            $this->expectExceptionMessage("Unable to encode value as JSON");
            Json::encode(["resource" => $resource]);
        } finally {
            fclose($resource);
        }
    }

    public function testBase64AndMediaRejectInvalidPayloads(): void
    {
        self::assertSame("cGF5bG9hZA==", Base64::encode("payload"));
        self::assertSame("payload", Base64::decode("cGF5bG9hZA=="));
        self::assertSame(
            "payload",
            Media::decodeBase64(Media::encodeBase64("payload")),
        );
        self::assertSame(
            "data:text/plain;base64,cGF5bG9hZA==",
            Media::dataUrl("payload", "text/plain"),
        );

        try {
            Base64::decode("not valid base64!");
            self::fail("Expected invalid base64 to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Invalid base64 content.",
                $exception->getMessage(),
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid base64 payload.");

        Media::decodeBase64("not valid base64!");
    }

    public function testMimeHelpersNormalizeFormatsAndFallbacks(): void
    {
        self::assertSame("image/png", Mime::toMimeType(".PNG"));
        self::assertSame(
            "application/octet-stream",
            Mime::toMimeType("unknown"),
        );
        self::assertSame(
            "jpeg",
            Mime::toMediaFormat("image/jpeg; charset=binary"),
        );
        self::assertSame(
            "x-custom",
            Mime::toMediaFormat("application/x-custom"),
        );
        self::assertSame("rawformat", Mime::toMediaFormat("RawFormat"));

        self::assertSame("image/jpeg", Media::mimeTypeForFormat("jpg"));
        self::assertSame(
            "fallback/type",
            Media::mimeTypeForFormat("unknown", "fallback/type"),
        );
        self::assertSame(
            "docx",
            Media::toMediaFormat(
                "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
            ),
        );
        self::assertNull(Media::toMediaFormat("application/octet-stream"));
    }
}
