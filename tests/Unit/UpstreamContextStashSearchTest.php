<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Strands\ContextManager\StashSearch;

final class UpstreamContextStashSearchTest extends TestCase
{
    public function testPatternMatchShowsMatchedLineWithSurroundingContext(): void
    {
        $result = StashSearch::searchContent("a\nneedle\nc\nd\ne", 'needle');

        self::assertSame(
            "[1 match for /needle/]\n\n  1| a\n> 2| needle\n  3| c\n  4| d\n  5| e",
            $result,
        );
    }

    public function testContextLinesLimitTheVisibleWindow(): void
    {
        $result = StashSearch::searchContent("a\nneedle\nc\nd\ne", 'needle', null, 0);

        self::assertSame("[1 match for /needle/]\n\n> 2| needle", $result);
    }

    public function testValidRegexIsAppliedAsARegex(): void
    {
        $result = StashSearch::searchContent("line1\nline2\nother", 'l.+2');

        self::assertSame(
            "[1 match for /l.+2/]\n\n  1| line1\n> 2| line2\n  3| other",
            $result,
        );
    }

    public function testInvalidRegexFallsBackToCaseSensitiveLiteralSearch(): void
    {
        $result = StashSearch::searchContent("abc\ne[dC", 'e[d');

        self::assertSame("[1 match for /e[d/]\n\n  1| abc\n> 2| e[dC", $result);

        self::assertSame(
            "No matches found for pattern 'e[d' (searched 2 lines).",
            StashSearch::searchContent("abc\nE[dC", 'e[d'),
        );
    }

    public function testNestedQuantifierGuardFallsBackToLiteralSearch(): void
    {
        $result = StashSearch::searchContent('a*)*B', 'a*)*');

        self::assertSame("[1 match for /a*)*/]\n\n> 1| a*)*B", $result);
    }

    public function testMultipleMatchesArePluralizedAndLineRangesAreLabeled(): void
    {
        $lines = [];
        for ($i = 1; $i <= 10; $i++) {
            $lines[] = sprintf('line%02d', $i);
        }
        $text = implode("\n", $lines);

        $result = StashSearch::searchContent($text, 'line', null, 0);

        self::assertSame(
            '[10 matches for /line/]'
            . "\n\n"
            . ">  1| line01\n>  2| line02\n>  3| line03\n>  4| line04\n>  5| line05"
            . "\n>  6| line06\n>  7| line07\n>  8| line08\n>  9| line09\n> 10| line10",
            $result,
        );
    }

    public function testLineRangeReturnsAnInclusiveOneIndexedSpan(): void
    {
        $result = StashSearch::searchContent("a\nb\nc\nd\ne\nf", null, ['start' => 2, 'end' => 4]);

        self::assertSame("[Lines 2-4 of 6]\n\n  2| b\n  3| c\n  4| d", $result);
    }

    public function testLineRangeRejectsImpossibleRanges(): void
    {
        $twoLines = "a\nb";
        try {
            StashSearch::searchContent($twoLines, null, ['start' => 0, 'end' => 2]);
            self::fail('A zero start should be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('line_range.start (0) must be >= 1.', $exception->getMessage());
        }

        try {
            StashSearch::searchContent($twoLines, null, ['start' => 3, 'end' => 2]);
            self::fail('An inverted range should be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('line_range.start (3) must be <= line_range.end (2).', $exception->getMessage());
        }

        try {
            StashSearch::searchContent($twoLines, null, ['start' => 5, 'end' => 8]);
            self::fail('A range beyond the content should be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('line_range.start (5) is beyond content length (2 lines).', $exception->getMessage());
        }
    }

    public function testEmptyContentReportsZeroLines(): void
    {
        self::assertSame('Content is empty (0 lines).', StashSearch::searchContent(''));
        // The empty check comes before line_range validation, upstream parity.
        self::assertSame(
            'Content is empty (0 lines).',
            StashSearch::searchContent('', null, ['start' => 0, 'end' => 3]),
        );
    }

    public function testLineRangeOutputIsTruncatedAtTheLastNewlineBeforeTheBudget(): void
    {
        $lines = [
            'aaaaaaaaaa',
            'bbbbbbbbbb',
            'cccccccccc',
            'dddddddddd',
            'eeeeeeeeee',
            'ffffffffff',
            'gggggggggg',
            'hhhhhhhhhh',
            'iiiiiiiiii',
            'jjjjjjjjjj',
        ];
        $text = implode("\n", $lines);

        self::assertSame(
            "[Lines 1-10 of 10]\n\n   1| aaaaaaaaaa\n\n[output truncated, narrow your range]",
            StashSearch::searchContent($text, null, ['start' => 1, 'end' => 10], 5, 25),
        );
    }

    public function testPatternOutputIsTruncatedWhenTheBodyExceedsTheBudget(): void
    {
        $lines = [];
        for ($i = 1; $i <= 10; $i++) {
            $lines[] = sprintf('line%02d', $i);
        }
        $text = implode("\n", $lines);

        self::assertSame(
            "[10 matches for /line/]\n\n>  1| line01\n>  2| line02\n>  3| line03\n\n[output truncated, narrow your search]",
            StashSearch::searchContent($text, 'line', null, 0, 50),
        );
    }

    public function testTruncatingBeforeTheEndOfTheFirstMatchRetainsThatLine(): void
    {
        $result = StashSearch::searchContent("short\nneedle " . str_repeat('é', 60) . "\nend", 'needle', null, 1, 30);

        self::assertSame(
            "[1 match for /needle/]\n\n  1| short\n> 2| needle ééééééé\n\n[output truncated, narrow your search]",
            $result,
        );
        self::assertTrue(mb_check_encoding($result, 'UTF-8'));
    }

    public function testOverlappingMatchWindowsDisplayEachLineOnce(): void
    {
        self::assertSame(
            "[2 matches for /needle/]\n\n  1| before\n> 2| needle a\n  3| middle\n> 4| needle b\n  5| after",
            StashSearch::searchContent("before\nneedle a\nmiddle\nneedle b\nafter", 'needle', null, PHP_INT_MAX),
        );
    }

    public function testNoMatchMessagesReportTheSearchedLineCount(): void
    {
        self::assertSame(
            "No matches found for pattern 'zzz' (searched 5 lines).",
            StashSearch::searchContent("a\nb\nc\nd\ne", 'zzz'),
        );
        self::assertSame(
            "No matches found for pattern 'zzz' in lines 2-4 (searched 3 lines).",
            StashSearch::searchContent("a\nb\nc\nd\ne", 'zzz', ['start' => 2, 'end' => 4]),
        );
    }

    public function testHeaderNeutralizesSlashesAndBracketsInThePattern(): void
    {
        self::assertSame(
            "[1 match for /a b c/]\n\n> 1| a/b]cX",
            StashSearch::searchContent('a/b]cX', 'a/b]c'),
        );
    }

    public function testPatternsLongerThanTwoHundredCharsAreTruncatedForMatching(): void
    {
        $huge = str_repeat('z', 250);

        self::assertSame(
            "No matches found for pattern '" . $huge . "' (searched 1 lines).",
            StashSearch::searchContent('abc', $huge),
        );

        $result = StashSearch::searchContent($huge, $huge);
        self::assertStringStartsWith('[1 match for /' . str_repeat('z', 50) . '/]', $result);
        self::assertStringContainsString('> 1| ' . $huge, $result);
    }
}
