<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use InvalidArgumentException;

/**
 * Search and formatting utilities for offloaded content.
 *
 * Provides grep-like pattern matching and line-range random access over
 * stored text content, with output capped to a character budget.
 */
final class StashSearch
{
    private const DELIMITER = "\x01";

    private const MAX_PATTERN_LENGTH = 200;

    /**
     * Best-effort heuristic; does not catch all catastrophic patterns
     * (e.g. (.*a){12}$). Ported regex for PHP PCRE.
     */
    private const NESTED_QUANTIFIER_PATTERN = '/[+*]\s*\)\s*[+*]/';

    /**
     * Search offloaded text content by pattern or line range.
     *
     * Args:
     *     text: The full text content to search.
     *     pattern: Regex or keyword to grep for.
     *     lineRange: 1-indexed inclusive line range, as {'start': int, 'end': int}.
     *     contextLines: Lines before and after each match.
     *     maxChars: Maximum output size in characters; results are truncated beyond this.
     *
     * Returns:
     *     Formatted search results with line numbers, or a message reporting
     *     empty content or no matches.
     *
     * Throws:
     *     InvalidArgumentException: If lineRange is not a 1-indexed, non-empty
     *     range within the content.
     *
     * @param array{start: int, end: int}|null $lineRange
     */
    public static function searchContent(
        string $text,
        ?string $pattern = null,
        ?array $lineRange = null,
        int $contextLines = 5,
        int $maxChars = 10_000,
    ): string {
        $lines = explode("\n", $text);
        $totalLines = count($lines);

        if ($totalLines === 0 || ($totalLines === 1 && ($lines[0] ?? '') === '')) {
            return 'Content is empty (0 lines).';
        }

        $scopeStart = 0;
        $scopeEnd = $totalLines - 1;
        $rangeStart = null;
        $rangeEnd = null;

        if ($lineRange !== null) {
            $rangeStart = $lineRange['start'] ?? null;
            $rangeEnd = $lineRange['end'] ?? null;
            if (!is_int($rangeStart) || !is_int($rangeEnd)) {
                throw new InvalidArgumentException(
                    "line_range must contain integer 'start' and 'end' values.",
                );
            }
            if ($rangeStart < 1) {
                throw new InvalidArgumentException(sprintf('line_range.start (%d) must be >= 1.', $rangeStart));
            }
            if ($rangeStart > $rangeEnd) {
                throw new InvalidArgumentException(sprintf(
                    'line_range.start (%d) must be <= line_range.end (%d).',
                    $rangeStart,
                    $rangeEnd,
                ));
            }
            if ($rangeStart > $totalLines) {
                throw new InvalidArgumentException(sprintf(
                    'line_range.start (%d) is beyond content length (%d lines).',
                    $rangeStart,
                    $totalLines,
                ));
            }
            $scopeStart = $rangeStart - 1;
            $scopeEnd = min($rangeEnd - 1, $totalLines - 1);
        }

        $contextLines = max(0, $contextLines);

        if ($pattern !== null && $pattern !== '') {
            $scopeLabel = $rangeStart !== null
                ? sprintf(' in lines %d-%d', $rangeStart, $scopeEnd + 1)
                : '';

            return self::searchByPattern(
                $lines,
                $pattern,
                $scopeStart,
                $scopeEnd,
                $contextLines,
                $maxChars,
                $scopeLabel,
            );
        }

        return self::searchByLineRange($lines, $scopeStart, $scopeEnd, $totalLines, $maxChars);
    }

    /** Cut output at the last newline before max_chars and append a truncation message. */
    private static function truncateOutput(string $output, int $maxChars, string $message): string
    {
        if (mb_strlen($output, 'UTF-8') <= $maxChars) {
            return $output;
        }

        $prefix = mb_substr($output, 0, max(0, $maxChars), 'UTF-8');
        $cut = strrpos($prefix, "\n");
        if ($cut !== false && $cut > 0) {
            $matchOffset = preg_match('/^>/m', $prefix, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : null;
            if ($matchOffset === null || $matchOffset <= $cut) {
                $prefix = substr($prefix, 0, $cut);
            }
        }

        return $prefix . "\n\n[" . $message . ']';
    }

    /**
     * Format line indices with line numbers, > prefixes for matches, and --- separators.
     *
     * @param list<string> $lines
     * @param list<int> $indices
     * @param list<int> $matchedIndices
     */
    private static function formatLines(array $lines, array $indices, array $matchedIndices): string
    {
        if ($indices === []) {
            return '';
        }

        $padWidth = strlen((string) ($indices[count($indices) - 1] + 1));
        $matched = array_fill_keys($matchedIndices, true);
        $output = [];
        $previous = null;
        foreach ($indices as $index) {
            if (is_int($previous) && $index > $previous + 1) {
                $output[] = '---';
            }
            $lineNumber = str_pad((string) ($index + 1), $padWidth, ' ', STR_PAD_LEFT);
            $prefix = isset($matched[$index]) ? '>' : ' ';
            $output[] = sprintf('%s %s| %s', $prefix, $lineNumber, $lines[$index] ?? '');
            $previous = $index;
        }

        return implode("\n", $output);
    }

    /**
     * Find lines matching a pattern, expand with context, and format with truncation.
     *
     * @param list<string> $lines
     */
    private static function searchByPattern(
        array $lines,
        string $pattern,
        int $scopeStart,
        int $scopeEnd,
        int $contextLines,
        int $maxChars,
        string $scopeLabel,
    ): string {
        $safeInput = mb_substr($pattern, 0, self::MAX_PATTERN_LENGTH, 'UTF-8');

        $literal = preg_match(self::NESTED_QUANTIFIER_PATTERN, $safeInput) === 1
            || @preg_match(self::DELIMITER . $safeInput . self::DELIMITER, '') === false;
        $searchPattern = self::DELIMITER
            . ($literal ? preg_quote($safeInput, self::DELIMITER) : $safeInput)
            . self::DELIMITER;

        /** @var list<int> $matched */
        $matched = [];
        for ($index = $scopeStart; $index <= $scopeEnd; $index++) {
            if (@preg_match($searchPattern, $lines[$index] ?? '') === 1) {
                $matched[] = $index;
            }
        }

        if ($matched === []) {
            return sprintf(
                "No matches found for pattern '%s'%s (searched %d lines).",
                $pattern,
                $scopeLabel,
                $scopeEnd - $scopeStart + 1,
            );
        }

        $visible = [];
        $previousEnd = $scopeStart - 1;
        foreach ($matched as $index) {
            $end = $index + min($scopeEnd - $index, $contextLines);
            for ($i = max($scopeStart, $index - $contextLines, $previousEnd + 1); $i <= $end; $i++) {
                $visible[] = $i;
            }
            $previousEnd = $end;
        }

        $header = sprintf(
            '[%d %s for /%s/%s]',
            count($matched),
            count($matched) === 1 ? 'match' : 'matches',
            self::headerSafePattern($pattern),
            $scopeLabel,
        );
        $body = self::formatLines($lines, $visible, $matched);
        $truncatedBody = self::truncateOutput($body, $maxChars, 'output truncated, narrow your search');

        return $header . "\n\n" . $truncatedBody;
    }

    /**
     * Format a contiguous range of lines with truncation.
     *
     * @param list<string> $lines
     */
    private static function searchByLineRange(
        array $lines,
        int $start,
        int $end,
        int $totalLines,
        int $maxChars,
    ): string {
        $header = sprintf('[Lines %d-%d of %d]', $start + 1, $end + 1, $totalLines);
        $body = self::formatLines($lines, range($start, $end), []);
        $truncatedBody = self::truncateOutput($body, $maxChars, 'output truncated, narrow your range');

        return $header . "\n\n" . $truncatedBody;
    }

    /** Neutralize line breaks and regex-formatting brackets for the result header. */
    private static function headerSafePattern(string $pattern): string
    {
        $sanitized = preg_replace("/[\n\r\/\]]/", ' ', $pattern);

        return mb_substr($sanitized ?? $pattern, 0, 50, 'UTF-8');
    }
}
