<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use GuzzleHttp\Exception\TransferException as GuzzleTransferException;
use InvalidArgumentException;
use Strands\Agent\CancellationSignal;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;

/**
 * Web fetch tool: fetch a URL and return relevant content about it.
 *
 * The mode parameter selects the extraction strategy at construction time:
 *
 * - agentic (default): HTML is converted to markdown and passed to an analyst
 *   model that answers prompt; the full page never enters the main agent's
 *   context.
 * - markdown: HTML is converted to clean markdown with scripts, styles, and
 *   noise stripped. Use when the agent needs full pages for reasoning.
 *
 * Networking is delegated to the optional client: when provided, the tool uses
 * it directly and will not close it. When null, a new client is created per
 * request with a default 5 second timeout.
 */
final class WebFetch
{
    public const DEFAULT_NAME = 'web_fetch';

    /** Description for the markdown web fetch tool. */
    public const DESCRIPTION_MARKDOWN =
        'Fetches an HTTP(S) URL and returns its content as clean markdown. '
        . 'HTML pages are converted to markdown with scripts, styles, and noise stripped; '
        . 'other content types are returned as-is.';

    /** Description for the agentic web fetch tool. */
    public const DESCRIPTION_AGENTIC =
        'Fetches an HTTP(S) URL and answers a prompt about its content. '
        . 'The analyst processes the page directly so the full content never enters '
        . "the main agent's context. "
        . 'The prompt parameter is required.';

    /** Default per request byte budget for response bodies. */
    public const DEFAULT_MAX_BYTES = 5_242_880;

    /** Default character budget for content delivered to the model or analyst. */
    public const DEFAULT_MAX_CONTENT_CHARS = 50_000;

    /** Default extraction mode. */
    public const DEFAULT_MODE = 'agentic';

    /** Prompt the analyst answers a request about a single fetched web page. */
    public const ANALYST_PROMPT =
        'You answer a request about a single fetched web page. Use only the provided '
        . 'content; if it does not contain the answer, say so plainly. Be concise and '
        . 'factual, and preserve concrete details (names, numbers, quotes, links) '
        . 'relevant to the request.';

    private const REQUEST_HEADERS = [
        'User-Agent' => 'strands-agents-web-fetch/1.0',
        'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
    ];

    /** Marker appended when content is cut off at the character budget. */
    private const TRUNCATION_MARKER = "\n\n[content truncated]";

    /** Timeout in seconds applied when the tool owns the HTTP client. */
    private const OWNED_CLIENT_TIMEOUT_SECONDS = 5.0;

    /** Incremental body read granularity in bytes. */
    private const READ_CHUNK_BYTES = 8192;

    /**
     * Create a web fetch tool.
     *
     * Args: name (defaults to "web_fetch"); description shown to the model
     * (defaults to a mode-appropriate description); max_bytes: maximum response
     * body size, larger responses are rejected without buffering the entire body;
     * max_content_chars: maximum characters of extracted content delivered to the
     * model or analyst, truncated with a visible marker beyond that; client: when
     * provided, used directly and never closed; model: analyst model used in
     * agentic mode. Resolution order: this model, then the host agent's model
     * (the upstream WebFetchError leg when neither exists is unreachable here
     * because Agent::model() is non-nullable); mode: markdown or agentic.
     */
    public static function make(
        ?string $name = null,
        ?string $description = null,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $maxContentChars = self::DEFAULT_MAX_CONTENT_CHARS,
        ?ClientInterface $client = null,
        ?Model $model = null,
        string $mode = self::DEFAULT_MODE,
    ): Tool {
        if ($maxBytes <= 0) {
            throw new InvalidArgumentException(
                sprintf('max_bytes must be positive, got %d', $maxBytes),
            );
        }
        if ($maxContentChars <= 0) {
            throw new InvalidArgumentException(
                sprintf('max_content_chars must be positive, got %d', $maxContentChars),
            );
        }
        $agentic = match ($mode) {
            'markdown' => false,
            'agentic' => true,
            default => throw new InvalidArgumentException(
                sprintf("mode must be 'markdown' or 'agentic', got %s", var_export($mode, true)),
            ),
        };
        $properties = [
            'url' => [
                'type' => 'string',
                'description' => 'The URL to fetch. Must be ``http://`` or ``https://``.',
            ],
        ];
        $required = ['url'];
        if ($agentic) {
            $properties['prompt'] = [
                'type' => 'string',
                'description' => 'The question or instruction about the page content.',
            ];
            $required[] = 'prompt';
        }

        return new FunctionTool(
            $name ?? self::DEFAULT_NAME,
            $description ?? ($agentic ? self::DESCRIPTION_AGENTIC : self::DESCRIPTION_MARKDOWN),
            ['type' => 'object', 'properties' => $properties, 'required' => $required],
            static function (
                array $input,
                ToolContext $context
            ) use (
                $agentic,
                $maxBytes,
                $maxContentChars,
                $client,
                $model,
            ): string {
                $url = $input['url'] ?? null;
                if (!is_string($url)) {
                    throw new InvalidArgumentException(
                        sprintf('`url` must be a string, got %s', get_debug_type($url)),
                    );
                }

                if (!$agentic) {
                    ['contentType' => $contentType, 'text' => $bodyText] = self::fetchOnce(
                        $url,
                        $maxBytes,
                        $client,
                        $context->cancellationSignal,
                    );

                    return self::toDeliverable($contentType, $bodyText, $url, $maxContentChars);
                }

                $prompt = $input['prompt'] ?? null;
                if (!is_string($prompt) || trim($prompt) === '') {
                    throw new WebFetchException('web_fetch: agentic mode requires a non-empty prompt.');
                }

                // Resolution order mirrors upstream: the configured analyst model, then
                // the host agent's model. Agent::model() is non-nullable in this port,
                // so the final upstream leg (WebFetchError when neither exists) is
                // unreachable and therefore not represented here.
                $analystModel = $model ?? $context->agent->model();

                ['contentType' => $contentType, 'text' => $bodyText] = self::fetchOnce(
                    $url,
                    $maxBytes,
                    $client,
                    $context->cancellationSignal,
                );
                $content = self::toDeliverable($contentType, $bodyText, $url, $maxContentChars);

                return self::analystAnswer(
                    $analystModel,
                    $url,
                    $prompt,
                    $content,
                    $context->cancellationSignal,
                );
            },
        );
    }

    /**
     * Convert fetched body text for delivery: HTML/XML is turned into markdown,
     * anything else is returned as-is; content beyond the character budget is
     * truncated with a visible marker.
     */
    private static function toDeliverable(
        string $contentType,
        string $bodyText,
        string $url,
        int $maxContentChars,
    ): string {
        $isMarkup = str_contains(strtolower($contentType), 'html')
            || str_contains(strtolower($contentType), 'xml');
        $content = $isMarkup ? HtmlToMarkdown::convert($bodyText) : $bodyText;
        if (mb_strlen($content) > $maxContentChars) {
            return self::truncate($content, $maxContentChars);
        }

        return $content;
    }

    /** Cut content at the character budget, appending the truncation marker. */
    private static function truncate(string $content, int $maxContentChars): string
    {
        return mb_substr($content, 0, $maxContentChars) . self::TRUNCATION_MARKER;
    }

    /**
     * Run the analyst over the extracted content and return their answer,
     * mirroring upstream's fresh analyst agent (no history bleeds between fetches).
     *
     * @throws WebFetchException when the analyst model fails
     */
    private static function analystAnswer(
        Model $analystModel,
        string $url,
        string $prompt,
        string $content,
        ?CancellationSignal $cancellationSignal,
    ): string {
        $invokePrompt = "URL: {$url}\n\nRequest: {$prompt}\n\n--- Content ---\n{$content}";
        try {
            $generator = $analystModel->streamAggregated(
                [Message::user([new TextBlock($invokePrompt)])],
                new StreamOptions(systemPrompt: self::ANALYST_PROMPT, cancellationSignal: $cancellationSignal),
            );
            foreach ($generator as $analystEvent) {
                // Streamed analyst events are drained; the aggregated result carries the answer.
            }
            $analystResult = $generator->getReturn();
        } catch (\Throwable $exception) {
            throw new WebFetchException(
                sprintf('Web fetch analyst failed for %s: %s', $url, $exception->getMessage()),
                0,
                $exception,
            );
        }

        // Mirror upstream str(AgentResult): text blocks concatenated each with a newline.
        $answer = '';
        foreach ($analystResult->message->content as $block) {
            if ($block instanceof TextBlock) {
                $answer .= $block->text . "\n";
            }
        }

        return $answer;
    }

    /**
     * Perform one HTTP GET, returning (content type, decoded body text).
     *
     * The body is consumed incrementally so responses beyond the byte budget are
     * rejected without buffering the entire body.
     *
     * @return array{contentType: string, text: string}
     * @throws WebFetchException on cancellation, timeout, transport failure, HTTP
     *   error status, or a body exceeding max_bytes
     */
    private static function fetchOnce(
        string $url,
        int $maxBytes,
        ?ClientInterface $client,
        ?CancellationSignal $cancellationSignal,
    ): array {
        if ($cancellationSignal !== null && $cancellationSignal->isCancelled()) {
            throw new WebFetchException('Web fetch tool request cancelled');
        }

        if (!self::isHttpScheme($url)) {
            // Mirrors the transport rejecting non-HTTP(S) schemes.
            throw new WebFetchException(
                "Fetch failed: Request URL is missing an 'http://' or 'https://' scheme.",
            );
        }

        // When no client is provided a per-request client is used; like upstream it is
        // never reused across requests, and a provided client is never closed by the tool.
        $activeClient = $client ?? new Client(['timeout' => self::OWNED_CLIENT_TIMEOUT_SECONDS]);

        try {
            $response = $activeClient->request('GET', $url, [
                'headers' => self::REQUEST_HEADERS,
                'http_errors' => false,
                'stream' => true,
            ]);
        } catch (GuzzleConnectException $error) {
            throw new WebFetchException(
                sprintf('Fetch timed out: %s', var_export($url, true)),
                0,
                $error,
            );
        } catch (GuzzleTransferException | \InvalidArgumentException | \RuntimeException $error) {
            throw new WebFetchException(
                sprintf('Fetch failed: %s', $error->getMessage()),
                0,
                $error,
            );
        }

        $contentType = $response->getHeaderLine('content-type');
        if ($response->getStatusCode() >= 400) {
            throw new WebFetchException(sprintf(
                'HTTP %d %s',
                $response->getStatusCode(),
                $response->getReasonPhrase(),
            ));
        }

        $chunks = [];
        $total = 0;
        $stream = $response->getBody();
        while (!$stream->eof()) {
            if ($cancellationSignal !== null && $cancellationSignal->isCancelled()) {
                throw new WebFetchException('Web fetch tool request cancelled');
            }
            $chunk = $stream->read(self::READ_CHUNK_BYTES);
            if ($chunk === '') {
                break;
            }
            $total += strlen($chunk);
            if ($total > $maxBytes) {
                throw new WebFetchException(sprintf(
                    'Response body exceeded %d bytes. Refusing to buffer more.',
                    $maxBytes,
                ));
            }
            $chunks[] = $chunk;
        }
        $body = implode('', $chunks);

        $charset = self::parseCharset($contentType);

        return ['contentType' => $contentType, 'text' => self::decodedBody($body, $charset)];
    }

    /** Extract the charset from a Content-Type header, defaulting to utf-8. */
    private static function parseCharset(string $contentType): string
    {
        foreach (explode(';', $contentType) as $part) {
            $part = trim($part);
            if (stripos($part, 'charset=') === 0) {
                $value = trim(substr($part, 8));
                $value = trim($value, "'\"");
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return 'utf-8';
    }

    /** Decode the payload into UTF-8, falling back to utf-8 for unknown charsets. */
    private static function decodedBody(string $payload, string $charset): string
    {
        foreach (mb_list_encodings() as $encoding) {
            if (!self::sameEncoding($encoding, $charset)) {
                continue;
            }
            try {
                return (string) mb_convert_encoding($payload, 'UTF-8', $encoding);
            } catch (\ValueError) {
                break;
            }
        }

        // mbstring understands most encodings through aliases (case-insensitively).
        // Pseudo-encodings (Base64, Uuencode, HTML-Entities, Quoted-Printable) are
        // skipped: enumerating their aliases is deprecated in ext-mbstring.
        foreach (mb_list_encodings() as $encoding) {
            if (preg_match('/^(BASE64|UUENCODE|HTML-ENTITIES|Quoted-Printable)$/iD', $encoding) === 1) {
                continue;
            }
            try {
                foreach (mb_encoding_aliases($encoding) as $alias) {
                    if (self::sameEncoding((string) $alias, $charset)) {
                        return (string) mb_convert_encoding($payload, 'UTF-8', $encoding);
                    }
                }
            } catch (\ValueError) {
                continue;
            }
        }

        // Unknown charset: mirror upstream's LookupError fallback with replaced bytes.
        return (string) mb_convert_encoding($payload, 'UTF-8', 'UTF-8');
    }

    private static function sameEncoding(string $left, string $right): bool
    {
        $normalize = static fn (string $name): string =>
            strtolower(str_replace(['-', '_', ' '], '', $name));

        return $normalize($left) === $normalize($right);
    }

    private static function isHttpScheme(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true);
    }
}
