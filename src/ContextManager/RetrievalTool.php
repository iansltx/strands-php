<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use InvalidArgumentException;
use Strands\Exceptions\ToolException;
use Strands\Messages\AudioBlock;
use Strands\Messages\CachePointBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\Role;
use Strands\Messages\SummaryBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolReferenceBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Support\Json;
use Strands\Session\SessionCodec;

/**
 * Retrieval tool for accessing stashed (L1) content.
 *
 * Registered automatically when the ContextManager has storage configured.
 */
final class RetrievalTool
{
    public const NAME = 'retrieve_context';

    private const DEFAULT_MAX_RESULT_TOKENS = 10_000;

    private const DESCRIPTION =
        "Retrieve content that was offloaded from context.\n\n"
        . 'When content is offloaded (truncated, dropped, or summarized), the original is persisted and a reference'
        . ' is left in its place. Pass only the ID inside the [ref: <id>] marker.' . "\n\n"
        . "Options:\n"
        . '  - pattern: regex/keyword to find matching lines with context' . "\n"
        . '  - line_range: { start, end } to read a specific span' . "\n"
        . '  - Without pattern/line_range: returns the full original content' . "\n\n"
        . "Examples:\n"
        . '  { reference: "tu_abc123", pattern: "error" }' . "\n"
        . '  { reference: "tu_abc123", line_range: { start: 10, end: 25 } }' . "\n"
        . '  { reference: "tu_abc123" }';

    /** Create the retrieve_context tool backed by the archive. */
    public static function create(Archive $stash, ?int $maxResultTokens = null): Tool
    {
        $maxChars = ($maxResultTokens ?? self::DEFAULT_MAX_RESULT_TOKENS) * TruncateMethod::CHARS_PER_TOKEN;

        return new FunctionTool(
            self::NAME,
            self::DESCRIPTION,
            self::inputSchema(),
            static function (array $input, ToolContext $context) use ($stash, $maxChars): mixed {
                return self::invoke($stash, $maxChars, $input);
            },
        );
    }

    /**
     * Track tool-use IDs from retrieve_context calls for loop prevention.
     *
     * @return list<string>
     */
    public static function retrievalToolUseIds(Message $message): array
    {
        if ($message->role !== Role::Assistant) {
            return [];
        }

        $ids = [];
        foreach ($message->content as $block) {
            if ($block instanceof ToolUseBlock && $block->name === self::NAME) {
                $ids[] = $block->toolUseId;
            }
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'reference' => [
                    'type' => 'string',
                    'description' => 'The ID inside the [ref: <id>] marker.',
                ],
                'pattern' => [
                    'type' => 'string',
                    'description' => 'Regex or keyword to grep for. Returns matching lines with context.',
                ],
                'line_range' => [
                    'type' => 'object',
                    'description' => 'Line range to extract (1-indexed, inclusive).',
                    'properties' => [
                        'start' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => 'First line to return.',
                        ],
                        'end' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'description' => 'Last line to return.',
                        ],
                    ],
                    'required' => ['start', 'end'],
                ],
                'context_lines' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'description' => 'Lines of context around each match (default: 5).',
                ],
            ],
            'required' => ['reference'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return mixed
     */
    private static function invoke(Archive $stash, int $maxChars, array $input): mixed
    {
        $reference = $input['reference'] ?? null;
        if (!is_string($reference)) {
            throw new ToolException('reference not found: ' . Json::stringify($reference));
        }

        $pattern = null;
        if (isset($input['pattern']) && is_string($input['pattern'])) {
            $pattern = $input['pattern'];
        }

        $lineRange = isset($input['line_range']) && is_array($input['line_range'])
            ? $input['line_range']
            : null;

        $contextLines = isset($input['context_lines']) && is_int($input['context_lines'])
            ? $input['context_lines']
            : null;

        $reference = trim($reference);
        $entries = self::resolve($stash, $reference);
        if ($entries === []) {
            throw new ToolException(
                "reference not found: {$reference}. Pass only the ID from the archive marker. "
                . 'If you already did, the content is unavailable.',
            );
        }
        if (array_any($entries, static fn (mixed $entry): bool => $entry instanceof OffloadedBlock)) {
            throw new ToolException("Original content for {$reference} is no longer available.");
        }

        if ($pattern === null && $lineRange === null) {
            return self::fullContent($entries, $maxChars);
        }

        $textContent = self::joinText(array_map(self::extractSearchableText(...), $entries));
        if ($textContent === null || $textContent === '') {
            throw new ToolException(
                'cannot search non-text content. Omit pattern/line_range to retrieve full content.',
            );
        }

        $rangePair = null;
        if ($lineRange !== null) {
            try {
                $rangePair = [
                    'start' => self::rangeInt($lineRange, 'start'),
                    'end' => self::rangeInt($lineRange, 'end'),
                ];
            } catch (InvalidArgumentException $invalid) {
                throw new ToolException("invalid line_range: {$invalid->getMessage()}");
            }
        }

        try {
            return StashSearch::searchContent(
                $textContent,
                $pattern,
                $rangePair,
                $contextLines ?? 5,
                $maxChars,
            );
        } catch (InvalidArgumentException $searchError) {
            throw new ToolException($searchError->getMessage());
        }
    }

    /**
     * @return list<ContentBlock|list<Message>>
     */
    private static function resolve(Archive $archive, string $reference): array
    {
        if ($reference === '') {
            return [];
        }
        $entries = [];
        $keys = $archive->keysOf($reference);
        foreach ($keys === [] ? [$reference] : $keys as $key) {
            $value = $archive->retrieve($key);
            if (!is_array($value)) {
                continue;
            }
            $range = array_is_list($value) ? $value : ($value['messages'] ?? null);
            if (is_array($range) && $range !== []) {
                $messages = self::decodeMessages($range);
                if ($messages !== []) {
                    $entries[] = $messages;
                }
                continue;
            }
            try {
                /** @var array<string, mixed> $value */
                $entries[] = ContentBlockFactory::fromArray($value);
            } catch (InvalidArgumentException | \ValueError) {
                // Ignore older entries whose content type is unavailable.
            }
        }

        return $entries;
    }

    /**
     * @param array<array-key, mixed> $range
     * @return list<Message>
     */
    private static function decodeMessages(array $range): array
    {
        $messages = [];
        foreach ($range as $value) {
            if (!is_array($value) || !is_string($value['role'] ?? null) || !is_array($value['content'] ?? null)) {
                return [];
            }
            try {
                /** @var array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>, tracking_id?: string} $value */
                $messages[] = Message::fromArray($value);
            } catch (InvalidArgumentException | \ValueError | \TypeError) {
                return [];
            }
        }

        return $messages;
    }

    /**
     * @param list<ContentBlock|list<Message>> $entries
     * @return list<ContentBlock>
     */
    private static function fullContent(array $entries, int $maxChars): array
    {
        $result = [];
        $budget = $maxChars;
        foreach ($entries as $entry) {
            $blocks = is_array($entry) ? SummarizeMethod::flattenMessagesToContent($entry) : [$entry];
            foreach ($blocks as $block) {
                if ($block instanceof CachePointBlock || $block instanceof ToolReferenceBlock) {
                    continue;
                }
                if ($block instanceof ImageBlock || $block instanceof DocumentBlock || $block instanceof VideoBlock || $block instanceof AudioBlock) {
                    $result[] = $block;
                    continue;
                }
                $text = self::extractSearchableText($block) ?? Json::encode(SessionCodec::encode($block->toArray()));
                if ($block instanceof ToolUseBlock) {
                    $text = '[tool call: ' . $block->name . '] ' . Json::encode(SessionCodec::encode($block->input));
                }
                if (strlen($text) <= $budget) {
                    $result[] = $block instanceof TextBlock || $block instanceof JsonBlock ? $block : new TextBlock($text);
                    $budget -= strlen($text);
                } elseif ($budget > 0) {
                    $result[] = new TextBlock(substr($text, 0, $budget) . "\n\n[truncated]");
                    $budget = 0;
                }
            }
        }

        return $result;
    }

    /** @param ContentBlock|list<Message> $entry */
    private static function extractSearchableText(ContentBlock|array $entry): ?string
    {
        if (is_array($entry)) {
            return self::joinText(array_map(
                static fn (Message $message): ?string => self::joinText(array_map(self::extractSearchableText(...), $message->content)),
                $entry,
            ));
        }

        return match (true) {
            $entry instanceof TextBlock, $entry instanceof SummaryBlock => $entry->text,
            $entry instanceof JsonBlock => self::prettyJson($entry->json),
            $entry instanceof ToolResultBlock => self::joinText(array_map(self::extractSearchableText(...), $entry->content)),
            $entry instanceof CitationsBlock => self::joinText(array_column($entry->content, 'text')),
            default => null,
        };
    }

    /** @param list<string|null> $parts */
    private static function joinText(array $parts): ?string
    {
        $present = array_filter($parts, is_string(...));

        return $present === [] ? null : implode("\n", $present);
    }

    /**
     * @param array<int|string, mixed> $range
     */
    private static function rangeInt(array $range, string $key): int
    {
        $value = $range[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidArgumentException(sprintf("'%s' must be an integer.", $key));
    }

    /**
     * Render a JSON payload with two-space indentation and unescaped
     * slashes/unicode. JSON_PRETTY_PRINT indents four spaces; collapse the
     * leading indentation groups to match the two-space layout.
     *
     * @return string
     */
    private static function prettyJson(mixed $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        if ($encoded === false) {
            // Non-UTF8 payloads stay renderable once byte-safe encoded.
            $encoded = Json::encode(SessionCodec::encode($value));
        }

        $collapsed = preg_replace_callback(
            '/^(?: {4})+/m',
            static fn (array $match): string => str_repeat(' ', intdiv(strlen((string) $match[0]), 2)),
            $encoded,
        );

        return $collapsed ?? $encoded;
    }
}
