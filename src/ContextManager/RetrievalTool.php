<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use InvalidArgumentException;
use Strands\Exceptions\ToolException;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\ToolUseBlock;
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
        . ' key is left in its place. Use this tool with that reference to access the original content.' . "\n\n"
        . "Options:\n"
        . '  - pattern: regex/keyword to find matching lines with context' . "\n"
        . '  - line_range: { start, end } to read a specific span' . "\n"
        . '  - Without pattern/line_range: returns the full original content' . "\n\n"
        . "Examples:\n"
        . '  { reference: "tu_abc123_0", pattern: "error" }' . "\n"
        . '  { reference: "tu_abc123_0", line_range: { start: 10, end: 25 } }' . "\n"
        . '  { reference: "tu_abc123_0" }';

    /** Create the retrieve_context tool backed by the given stash. */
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
                    'description' => 'The reference key from the offload placeholder.',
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

        $value = $stash->retrieve($reference);
        if ($value === null) {
            throw new ToolException("reference not found: {$reference}");
        }

        if ($pattern === null && $lineRange === null) {
            return self::fullContent($value, $maxChars);
        }

        $textContent = self::extractSearchableText($value);
        if ($textContent === null) {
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
     * Return the full decoded value as text, restoring media blocks directly.
     *
     * @return mixed
     */
    private static function fullContent(mixed $value, int $maxChars): mixed
    {
        if (is_array($value) && (isset($value['image']) || isset($value['document']))) {
            /** @var array<string, mixed> $value */
            return ContentBlockFactory::fromArray($value);
        }

        $fullText = Json::encode(SessionCodec::encode($value));
        if (strlen($fullText) > $maxChars) {
            $fullText = substr($fullText, 0, $maxChars) . "\n\n[truncated]";
        }

        return $fullText;
    }

    /**
     * Extract searchable text from decoded stash data.
     *
     * @param array<int|string, mixed> $data
     */
    private static function extractSearchableText(mixed $data): ?string
    {
        if (is_string($data)) {
            return $data;
        }
        if (!is_array($data)) {
            return null;
        }

        $text = $data['text'] ?? null;
        if (is_string($text)) {
            return $text;
        }

        if (array_key_exists('json', $data) && $data['json'] !== null) {
            return self::prettyJson($data['json']);
        }

        return null;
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
