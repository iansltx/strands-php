<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Messages\CachePointBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\DocumentBlock;
use Strands\Messages\GuardContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\S3Location;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;

final class MessageValueObjectCoverageTest extends TestCase
{
    public function testContentBlockFactoryCreatesEverySupportedBlockShape(): void
    {
        self::assertInstanceOf(
            TextBlock::class,
            ContentBlockFactory::fromArray(["text" => "hello"]),
        );
        self::assertInstanceOf(
            JsonBlock::class,
            ContentBlockFactory::fromArray(["json" => ["ok" => true]]),
        );
        self::assertInstanceOf(
            ToolUseBlock::class,
            ContentBlockFactory::fromArray([
                "toolUse" => [
                    "name" => "lookup",
                    "toolUseId" => "tool-1",
                    "input" => ["q" => "php"],
                    "reasoningSignature" => "sig-1",
                ],
            ]),
        );
        self::assertInstanceOf(
            ToolResultBlock::class,
            ContentBlockFactory::fromArray([
                "toolResult" => [
                    "toolUseId" => "tool-1",
                    "status" => "success",
                    "content" => [["text" => "done"]],
                ],
            ]),
        );
        self::assertInstanceOf(
            ReasoningBlock::class,
            ContentBlockFactory::fromArray([
                "reasoningContent" => [
                    "reasoningText" => [
                        "text" => "thinking",
                        "signature" => "sig-2",
                    ],
                    "redactedContent" => "redacted",
                ],
            ]),
        );
        self::assertInstanceOf(
            ReasoningBlock::class,
            ContentBlockFactory::fromArray([
                "reasoning" => [
                    "text" => "legacy",
                    "signature" => "sig-legacy",
                ],
            ]),
        );
        self::assertInstanceOf(
            CachePointBlock::class,
            ContentBlockFactory::fromArray([
                "cachePoint" => ["type" => "ephemeral", "ttl" => "PT1M"],
            ]),
        );
        self::assertInstanceOf(
            GuardContentBlock::class,
            ContentBlockFactory::fromArray([
                "guardContent" => [
                    "text" => [
                        "text" => "safe",
                        "qualifiers" => ["query"],
                    ],
                ],
            ]),
        );
        self::assertInstanceOf(
            ImageBlock::class,
            ContentBlockFactory::fromArray([
                "image" => [
                    "format" => "png",
                    "source" => [
                        "location" => ["uri" => "s3://bucket/image.png"],
                    ],
                ],
            ]),
        );
        self::assertInstanceOf(
            VideoBlock::class,
            ContentBlockFactory::fromArray([
                "video" => [
                    "format" => "mp4",
                    "source" => ["bytes" => "video-bytes"],
                ],
            ]),
        );
        self::assertInstanceOf(
            DocumentBlock::class,
            ContentBlockFactory::fromArray([
                "document" => [
                    "name" => "readme",
                    "format" => "md",
                    "source" => ["text" => "# Hello"],
                ],
            ]),
        );
        self::assertInstanceOf(
            CitationsBlock::class,
            ContentBlockFactory::fromArray([
                "citationsContent" => [
                    "citations" => [["title" => "source"]],
                    "content" => [["text" => "answer"]],
                ],
            ]),
        );
        self::assertInstanceOf(
            CitationsBlock::class,
            ContentBlockFactory::fromArray([
                "citations" => [
                    "citations" => [["title" => "legacy-source"]],
                    "content" => [["text" => "legacy-answer"]],
                ],
            ]),
        );
    }

    public function testReasoningCitationCachePointAndStopReasonSupportLegacyForms(): void
    {
        $reasoning = new ReasoningBlock(
            text: "thinking",
            signature: "sig-1",
            redactedContent: "redacted",
        );
        self::assertSame(
            [
                "reasoningContent" => [
                    "reasoningText" => [
                        "text" => "thinking",
                        "signature" => "sig-1",
                    ],
                    "redactedContent" => "redacted",
                ],
            ],
            $reasoning->toArray(),
        );
        self::assertSame($reasoning->toArray(), $reasoning->jsonSerialize());
        self::assertSame(
            [
                "reasoning" => [
                    "text" => "thinking",
                    "signature" => "sig-1",
                    "redactedContent" => "redacted",
                ],
            ],
            $reasoning->toLegacyArray(),
        );
        self::assertSame(
            "thinking",
            ReasoningBlock::fromArray($reasoning->toArray())->text,
        );
        self::assertSame(
            "sig-legacy",
            ReasoningBlock::fromArray([
                "reasoning" => [
                    "text" => "legacy",
                    "signature" => "sig-legacy",
                ],
            ])->signature,
        );

        $citations = new CitationsBlock(
            citations: [["title" => "RFC"]],
            content: [["text" => "Quoted text"]],
        );
        self::assertSame($citations->toArray(), $citations->jsonSerialize());
        self::assertSame(
            ["title" => "RFC"],
            CitationsBlock::fromArray($citations->toArray())->citations[0],
        );
        self::assertSame(
            "Legacy text",
            CitationsBlock::fromArray([
                "citations" => [
                    "citations" => [["title" => "Legacy RFC"]],
                    "content" => [["text" => "Legacy text"]],
                ],
            ])->content[0]["text"],
        );
        self::assertSame(
            [
                "citations" => [
                    "citations" => [["title" => "RFC"]],
                    "content" => [["text" => "Quoted text"]],
                ],
            ],
            $citations->toLegacyArray(),
        );

        $cachePoint = new CachePointBlock("ephemeral", "PT5M");
        self::assertSame(
            ["cachePoint" => ["type" => "ephemeral", "ttl" => "PT5M"]],
            $cachePoint->toArray(),
        );
        self::assertSame($cachePoint->toArray(), $cachePoint->jsonSerialize());
        self::assertSame(
            ["cachePoint" => ["cacheType" => "ephemeral"]],
            $cachePoint->toLegacyArray(),
        );
        self::assertSame(
            "ephemeral",
            CachePointBlock::fromArray([
                "cachePoint" => ["cacheType" => "ephemeral"],
            ])->cacheType,
        );

        self::assertSame(StopReason::EndTurn, StopReason::fromProvider("STOP"));
        self::assertSame(StopReason::ToolUse, StopReason::fromProvider("tool_use"));
        self::assertSame(
            StopReason::MaxTokens,
            StopReason::fromProvider("MAX_TOKENS"),
        );
        self::assertSame(
            StopReason::ContentFiltered,
            StopReason::fromProvider("SAFETY"),
        );
        self::assertSame(
            StopReason::GuardrailIntervened,
            StopReason::fromProvider("guardrail-intervened"),
        );
        self::assertSame(
            StopReason::StopSequence,
            StopReason::fromProvider("stop_sequence"),
        );
        self::assertSame(
            StopReason::ModelContextWindowExceeded,
            StopReason::fromProvider("model_context_window_exceeded"),
        );
        self::assertSame(
            StopReason::Cancelled,
            StopReason::fromProvider("cancelled"),
        );
        self::assertSame(
            StopReason::EndTurn,
            StopReason::fromProvider("unknown-provider-value"),
        );
    }

    public function testDocumentMediaAndS3LocationValidateAndSerialize(): void
    {
        $location = new S3Location("s3://bucket/path.txt", "owner-1");
        self::assertSame(
            [
                "type" => "s3",
                "uri" => "s3://bucket/path.txt",
                "bucketOwner" => "owner-1",
            ],
            $location->toArray(),
        );
        self::assertSame($location->toArray(), $location->jsonSerialize());
        self::assertSame(
            "s3://bucket/path.txt",
            S3Location::fromArray([
                "uri" => "s3://bucket/path.txt",
                "bucketOwner" => "owner-1",
            ])->uri,
        );

        $document = new DocumentBlock(
            name: "guide",
            format: "pdf",
            source: ["location" => $location],
            citations: ["enabled" => true],
            context: "reference",
        );
        self::assertSame(
            [
                "document" => [
                    "name" => "guide",
                    "format" => "pdf",
                    "source" => [
                        "location" => [
                            "type" => "s3",
                            "uri" => "s3://bucket/path.txt",
                            "bucketOwner" => "owner-1",
                        ],
                    ],
                    "citations" => ["enabled" => true],
                    "context" => "reference",
                ],
            ],
            $document->toArray(),
        );
        self::assertSame($document->toArray(), $document->jsonSerialize());
        self::assertSame(
            ["text" => "body"],
            DocumentBlock::fromArray([
                "document" => [
                    "name" => "guide",
                    "format" => "txt",
                    "source" => ["text" => "body"],
                ],
            ])->source,
        );

        $image = new ImageBlock("png", ["location" => $location]);
        self::assertSame(
            [
                "image" => [
                    "format" => "png",
                    "source" => [
                        "location" => [
                            "type" => "s3",
                            "uri" => "s3://bucket/path.txt",
                            "bucketOwner" => "owner-1",
                        ],
                    ],
                ],
            ],
            $image->toArray(),
        );
        self::assertSame($image->toArray(), $image->jsonSerialize());

        $video = new VideoBlock("mp4", ["location" => $location]);
        self::assertSame(
            [
                "video" => [
                    "format" => "mp4",
                    "source" => [
                        "location" => [
                            "type" => "s3",
                            "uri" => "s3://bucket/path.txt",
                            "bucketOwner" => "owner-1",
                        ],
                    ],
                ],
            ],
            $video->toArray(),
        );
        self::assertSame($video->toArray(), $video->jsonSerialize());
        self::assertSame(
            ["bytes" => "video"],
            VideoBlock::fromArray([
                "video" => [
                    "format" => "mp4",
                    "source" => ["bytes" => "video"],
                ],
            ])->source,
        );
    }

    public function testGuardAndToolResultBlocksValidateAndHydrate(): void
    {
        $guardText = new GuardContentBlock(
            text: ["text" => "safe", "qualifiers" => ["query"]],
        );
        self::assertSame(
            [
                "guardContent" => [
                    "text" => [
                        "text" => "safe",
                        "qualifiers" => ["query"],
                    ],
                ],
            ],
            $guardText->toArray(),
        );
        self::assertSame($guardText->toArray(), $guardText->jsonSerialize());
        self::assertSame(
            "safe",
            GuardContentBlock::fromArray($guardText->toArray())->text["text"],
        );

        $guardImage = new GuardContentBlock(
            image: [
                "format" => "png",
                "source" => ["bytes" => "image-data"],
            ],
        );
        self::assertSame(
            "png",
            GuardContentBlock::fromArray($guardImage->toArray())->image["format"],
        );

        $toolResult = new ToolResultBlock(
            toolUseId: "tool-1",
            status: "success",
            content: [new TextBlock("done"), new JsonBlock(["ok" => true])],
        );
        self::assertSame(
            [
                "toolResult" => [
                    "toolUseId" => "tool-1",
                    "status" => "success",
                    "content" => [
                        ["text" => "done"],
                        ["json" => ["ok" => true]],
                    ],
                ],
            ],
            $toolResult->toArray(),
        );
        self::assertSame($toolResult->toArray(), $toolResult->jsonSerialize());

        $hydrated = ToolResultBlock::fromArray([
            "toolResult" => [
                "toolUseId" => "tool-1",
                "status" => "error",
                "content" => [["text" => "failed"], "skip-me"],
            ],
        ]);
        self::assertSame("error", $hydrated->status);
        self::assertCount(1, $hydrated->content);
        self::assertInstanceOf(TextBlock::class, $hydrated->content[0]);
    }

    public function testInvalidValueObjectInputsRaiseHelpfulExceptions(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "S3 location URI must start with s3://.",
        );
        new S3Location("https://example.test/file.txt");
    }

    public function testDocumentGuardVideoAndToolResultValidationErrors(): void
    {
        try {
            new DocumentBlock("guide", "txt", []);
            self::fail("Expected missing document source variant to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Document source must include exactly one source variant.",
                $exception->getMessage(),
            );
        }

        try {
            DocumentBlock::fromArray([
                "document" => [
                    "name" => "guide",
                    "format" => "txt",
                    "source" => "not-an-array",
                ],
            ]);
            self::fail("Expected invalid document source payload to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Document source must be an array.",
                $exception->getMessage(),
            );
        }

        try {
            new GuardContentBlock();
            self::fail("Expected empty guard content to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Guard content must include text or image content.",
                $exception->getMessage(),
            );
        }

        try {
            new GuardContentBlock(
                text: ["text" => "safe"],
                image: ["format" => "png", "source" => ["bytes" => "x"]],
            );
            self::fail("Expected mixed guard content to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Guard content cannot include both text and image content.",
                $exception->getMessage(),
            );
        }

        try {
            new VideoBlock("mp4", ["bytes" => "x", "location" => ["uri" => "s3://bucket/file.mp4"]]);
            self::fail("Expected invalid video source to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Video source must include exactly one of bytes or location.",
                $exception->getMessage(),
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Tool result status must be success or error.",
        );
        new ToolResultBlock("tool-1", "pending", []);
    }
}
