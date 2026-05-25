<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\A2A\A2AContentPartAdapter;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\S3Location;
use Strands\Messages\TextBlock;
use Strands\Messages\VideoBlock;

final class A2AContentPartAdapterCoverageTest extends TestCase
{
    public function testPartsToContentBlocksHandleUrlsDefaultsAndInvalidBase64(): void
    {
        $blocks = A2AContentPartAdapter::partsToContentBlocks([
            ["json" => ["ok" => true]],
            [
                "kind" => "file",
                "file" => [
                    "bytes" => base64_encode("image-bytes"),
                    "mimeType" => "image/png",
                ],
            ],
            [
                "kind" => "file",
                "file" => [
                    "url" => "https://images.test/photo.png",
                    "mimeType" => "image/png",
                ],
            ],
            [
                "kind" => "file",
                "file" => [
                    "uri" => "s3://bucket/guide.pdf",
                    "mimeType" => "application/pdf",
                    "name" => "guide.pdf",
                ],
            ],
            [
                "kind" => "file",
                "file" => [
                    "bytes" => base64_encode("plain-bytes"),
                ],
            ],
            ["url" => "https://top.test/item"],
            [
                "kind" => "file",
                "file" => [
                    "bytes" => "!!!not-base64!!!",
                    "mimeType" => "image/png",
                ],
            ],
            ["kind" => "unknown"],
        ]);

        self::assertCount(6, $blocks);
        self::assertInstanceOf(JsonBlock::class, $blocks[0]);
        self::assertSame(["ok" => true], $blocks[0]->json);
        self::assertInstanceOf(ImageBlock::class, $blocks[1]);
        self::assertSame("image-bytes", $blocks[1]->source["bytes"] ?? null);
        self::assertInstanceOf(ImageBlock::class, $blocks[2]);
        self::assertSame(
            "https://images.test/photo.png",
            $blocks[2]->source["url"] ?? null,
        );
        self::assertInstanceOf(TextBlock::class, $blocks[3]);
        self::assertSame(
            "[File: guide (s3://bucket/guide.pdf)]",
            $blocks[3]->text,
        );
        self::assertInstanceOf(DocumentBlock::class, $blocks[4]);
        self::assertSame("txt", $blocks[4]->format);
        self::assertSame("document", $blocks[4]->name);
        self::assertSame("plain-bytes", $blocks[4]->source["bytes"] ?? null);
        self::assertInstanceOf(TextBlock::class, $blocks[5]);
        self::assertSame("https://top.test/item", $blocks[5]->text);
    }

    public function testContentBlocksToPartsHandleDocumentsLocationsAndFallbackMimeTypes(): void
    {
        $parts = A2AContentPartAdapter::contentBlocksToParts([
            new DocumentBlock("guide", "md", ["text" => "# heading"]),
            new DocumentBlock("pages", "txt", [
                "content" => [["text" => "one "], ["text" => "two"]],
            ]),
            new DocumentBlock("binary", "custom", [
                "location" => new S3Location("s3://bucket/doc.bin"),
            ]),
            new ImageBlock("heic", [
                "location" => ["uri" => "s3://bucket/image.heic"],
            ]),
            new VideoBlock("avi", [
                "location" => ["uri" => "s3://bucket/video.avi"],
            ]),
            new class implements ContentBlock {
                public function type(): string
                {
                    return "unknown";
                }

                public function toArray(): array
                {
                    return ["unknown" => true];
                }

                public function jsonSerialize(): array
                {
                    return $this->toArray();
                }
            },
        ]);

        self::assertSame(["kind" => "text", "text" => "# heading"], $parts[0]);
        self::assertSame(["kind" => "text", "text" => "one two"], $parts[1]);
        self::assertSame(
            [
                "kind" => "file",
                "file" => [
                    "uri" => "s3://bucket/doc.bin",
                    "mimeType" => "application/custom",
                    "name" => "binary",
                ],
            ],
            $parts[2],
        );
        self::assertSame("image/heic", $parts[3]["file"]["mimeType"]);
        self::assertSame("s3://bucket/image.heic", $parts[3]["file"]["uri"]);
        self::assertSame("video/avi", $parts[4]["file"]["mimeType"]);
        self::assertSame("s3://bucket/video.avi", $parts[4]["file"]["uri"]);
        self::assertCount(5, $parts);
    }
}
