<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\ContextManager\TruncateConfig;
use Strands\ContextManager\TruncateMethod;
use Strands\ContextManager\TruncatePreview;
use Strands\Exceptions\ToolException;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;

final class UpstreamContextTruncateMethodTest extends TestCase
{
    public function testWithinBudgetContentIsReturnedUnchanged(): void
    {
        $text = 'short text';
        self::assertSame($text, TruncateMethod::buildPreview($text, 1));

        $block = new TextBlock($text);
        self::assertSame($block, TruncateMethod::truncateTextBlock($block));

        $toolResult = new ToolResultBlock('tu-1', 'success', [new TextBlock($text)]);
        self::assertSame($toolResult, TruncateMethod::truncateToolResult($toolResult));
    }

    public function testHeadPreviewKeepsTheStartAndReportsElidedChars(): void
    {
        $text = 'HEAD' . str_repeat('c', 160) . 'TAIL';
        $config = new TruncateConfig(previewTokens: 10, preview: TruncatePreview::Head);

        self::assertSame(
            '[Truncated: 1 block, ~42 tokens]'
            . "\n\n"
            . 'HEAD' . str_repeat('c', 36)
            . "\n\n"
            . '[... 128 chars elided ...]',
            TruncateMethod::buildPreview($text, 1, $config),
        );
    }

    public function testTailPreviewKeepsTheEndAfterTheElidedMarker(): void
    {
        $text = 'HEAD' . str_repeat('c', 160) . 'TAIL';
        $config = new TruncateConfig(previewTokens: 10, preview: TruncatePreview::Tail);

        self::assertSame(
            '[Truncated: 1 block, ~42 tokens]'
            . "\n\n[... 128 chars elided ...]\n\n"
            . str_repeat('c', 36) . 'TAIL',
            TruncateMethod::buildPreview($text, 1, $config),
        );
    }

    public function testHeadTailPreviewSplitsAroundTheMarker(): void
    {
        $text = 'HEAD' . str_repeat('c', 160) . 'TAIL';
        $config = new TruncateConfig(previewTokens: 10, preview: TruncatePreview::HeadTail);

        self::assertSame(
            '[Truncated: 1 block, ~42 tokens]'
            . "\n\n"
            . 'HEAD' . str_repeat('c', 20)
            . "\n\n[... 128 chars elided ...]\n\n"
            . str_repeat('c', 12) . 'TAIL',
            TruncateMethod::buildPreview($text, 1, $config),
        );
    }

    public function testPreviewFallsBackToTheOriginalWhenTheResultWouldBeLonger(): void
    {
        $text = str_repeat('x', 45);
        $config = new TruncateConfig(previewTokens: 10, preview: TruncatePreview::Head);

        self::assertSame($text, TruncateMethod::buildPreview($text, 1, $config));
    }

    public function testPreviewCountsWholeUnicodeCharactersAtBothEnds(): void
    {
        $text = '🚀' . str_repeat('é', 98) . '🪴';
        $config = new TruncateConfig(previewTokens: 1, preview: TruncatePreview::HeadTail);

        self::assertSame(
            "[Truncated: 1 block, ~25 tokens]\n\n🚀é\n\n[... 96 chars elided ...]\n\né🪴",
            TruncateMethod::buildPreview($text, 1, $config),
        );
    }

    public function testElidedCountsAndTokenEstimatesUseThousandsSeparators(): void
    {
        $preview = TruncateMethod::buildPreview(str_repeat('y', 6000), 2);

        self::assertStringStartsWith('[Truncated: 2 blocks, ~1,500 tokens]', $preview);
        self::assertStringContainsString('[... 2,000 chars elided ...]', $preview);
    }

    public function testToolResultTruncationBuildsATextPreviewAndKeepsOpaqueBlocks(): void
    {
        $error = new ToolException('boom');
        $image = new ImageBlock('png', ['bytes' => "\x89PNG"]);
        $block = new ToolResultBlock('tu-1', 'error', [
            new TextBlock(str_repeat('t', 100)),
            new JsonBlock(['k' => 'ENDMARK']),
            $image,
        ], $error);

        $truncated = TruncateMethod::truncateToolResult(
            $block,
            new TruncateConfig(previewTokens: 10, preview: TruncatePreview::Tail),
        );

        self::assertNotSame($block, $truncated);
        self::assertSame('tu-1', $truncated->toolUseId);
        self::assertSame('error', $truncated->status);
        self::assertSame($error, $truncated->error);
        self::assertCount(2, $truncated->content);
        self::assertSame($image, $truncated->content[1]);

        $preview = $truncated->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $preview);
        self::assertSame(
            '[Truncated: 2 blocks, ~31 tokens]'
            . "\n\n[... 81 chars elided ...]\n\n"
            . str_repeat('t', 19)
            . "\n"
            . "{\n  \"k\": \"ENDMARK\"\n}",
            $preview->text,
        );
    }

    public function testToolResultsWithoutTextualContentAreUntouched(): void
    {
        $block = new ToolResultBlock('tu-1', 'success', [
            new ImageBlock('png', ['bytes' => "\x89PNG"]),
        ]);

        self::assertSame($block, TruncateMethod::truncateToolResult($block));
    }

    public function testTruncateTextBlockReplacesTheTextWhenOverBudget(): void
    {
        $block = new TextBlock(str_repeat('t', 200));

        $truncated = TruncateMethod::truncateTextBlock($block, new TruncateConfig(previewTokens: 10));

        self::assertInstanceOf(TextBlock::class, $truncated);
        self::assertSame(
            '[Truncated: 1 block, ~50 tokens]'
            . "\n\n"
            . str_repeat('t', 24)
            . "\n\n[... 160 chars elided ...]\n\n"
            . str_repeat('t', 16),
            $truncated->text,
        );
    }
}
