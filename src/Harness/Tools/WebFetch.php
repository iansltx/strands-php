<?php

/**
 * Derived from harness-py/src/strands_harness/tools/web_fetch.py (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Harness\Tools;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvocationContext;
use Strands\Agent\InvokeOptions;
use Strands\Models\CooperativeHttpHandler;
use Strands\Models\Model;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\Internal\Utf8Decoder;
use Strands\Harness\SandboxShell;
use Strands\Sandbox\PosixShell;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\VendedTools\WebFetch as SdkWebFetch;

/** The harness web fetch tool, with sandbox-routed HTTP and a fresh analyst for each prompt. */
final class WebFetch
{
    private const int TIMEOUT = 30;
    private const int MAX_BYTES = 5 * 1024 * 1024;
    private const int MAX_CHARS = 50_000;
    private const int CACHE_TTL = 900;
    private const string USER_AGENT = 'strands-harness/1.0';

    /** @var array<string, array{expiry: float, url: string, text: string}> */
    private array $cache = [];
    /** @var \Closure(): float */
    private readonly \Closure $now;

    /** @param (callable(): float)|null $now */
    private function __construct(
        private readonly Model $model,
        private readonly string $transport,
        private readonly ClientInterface $client,
        ?callable $now,
    ) {
        $this->now = $now === null ? static fn (): float => hrtime(true) / 1_000_000_000 : \Closure::fromCallable($now);
    }

    /** @param (callable(): float)|null $now */
    public static function make(Model $model, string $transport = 'curl', ?ClientInterface $client = null, ?callable $now = null): Tool
    {
        if (!in_array($transport, ['curl', 'direct'], true)) {
            throw new \InvalidArgumentException('Web fetch transport must be curl or direct.');
        }
        $tool = new self($model, $transport, $client ?? new Client(['handler' => HandlerStack::create(new CooperativeHttpHandler())]), $now);

        return new FunctionTool(
            'web_fetch',
            'Fetches an HTTP(S) URL and answers an optional prompt about its content. An empty prompt returns the page text.',
            ['type' => 'object', 'required' => ['url'], 'properties' => [
                'url' => ['type' => 'string', 'description' => 'The HTTP(S) URL to fetch.'],
                'prompt' => ['type' => 'string', 'description' => 'What to extract from or answer about the page.'],
            ]],
            $tool->invoke(...),
        );
    }

    /** @param array<string, mixed> $input */
    private function invoke(array $input, ToolContext $context): string
    {
        $url = $input['url'] ?? '';
        $prompt = $input['prompt'] ?? '';
        if (!is_string($url) || !is_string($prompt)) {
            throw new \InvalidArgumentException('Web fetch requires a URL and an optional text prompt.');
        }
        try {
            $url = self::validateUrl($url);
            $cached = $this->cache[$url] ?? null;
            if ($cached === null || $cached['expiry'] <= ($this->now)()) {
                [$effectiveUrl, $contentType, $bytes] = $this->transport === 'curl'
                    ? $this->sandboxFetch($url, $context) : $this->directFetch($url, $context);
                $cached = ['expiry' => ($this->now)() + self::CACHE_TTL, 'url' => $effectiveUrl,
                    'text' => self::text($contentType, $bytes)];
                $this->cache[$url] = $cached;
            }
        } catch (\Exception $error) {
            return sprintf('Failed to fetch %s: %s', $url, $error->getMessage());
        }
        if (trim($prompt) === '') {
            return $cached['text'];
        }
        $analyst = new Agent(new AgentConfig($this->model, systemPrompt: SdkWebFetch::ANALYST_PROMPT));
        $result = $analyst->invoke(sprintf("Fetched URL: %s\n\nRequest: %s\n\n--- Content ---\n%s", $cached['url'], $prompt, $cached['text']), new InvokeOptions(
            cancellationSignal: $context->cancellationSignal,
            invocationContext: InvocationContext::auxiliary($context->invocationContext),
        ));

        return $result->text();
    }

    private static function validateUrl(string $url): string
    {
        $url = trim($url);
        if (preg_match("~\\A[A-Za-z0-9._:/?#\\[\\]@!$&'()*+,;=%\\x7E-]+\\z~D", $url) !== 1) {
            throw new \InvalidArgumentException('Web fetch requires a percent-encoded URL without whitespace or control characters.');
        }
        $parsed = parse_url($url);
        if (!in_array(strtolower($parsed['scheme'] ?? ''), ['http', 'https'], true) || ($parsed['host'] ?? '') === '') {
            throw new \InvalidArgumentException('Web fetch requires an HTTP or HTTPS URL with a host.');
        }

        return $url;
    }

    /** @return array{string, string, string} Effective URL, content type, and body bytes. */
    private function sandboxFetch(string $url, ToolContext $context): array
    {
        $sandbox = $context->agent->sandbox();
        $powerShell = SandboxShell::isPowerShell($sandbox, $context->cancellationSignal);
        $command = $powerShell ? self::powerShellCommand($url) : self::posixCommand($url);
        $result = $sandbox->execute($command, new ExecuteOptions(timeout: self::TIMEOUT + 5, signal: $context->cancellationSignal));
        if ($result->exitCode !== 0) {
            throw new \RuntimeException(trim($result->stderr) ?: 'curl exited with code ' . $result->exitCode);
        }
        $fields = explode("\n", $result->stdout, 3);
        if (count($fields) !== 3) {
            throw new \RuntimeException('The sandbox returned an incomplete web fetch response.');
        }
        [$contentType, $effectiveUrl, $encoded] = $fields;
        $body = base64_decode($encoded, true);
        if ($body === false) {
            throw new \RuntimeException('The sandbox returned an invalid HTTP body encoding.');
        }

        return [trim($effectiveUrl) ?: $url, trim($contentType), substr($body, 0, self::MAX_BYTES)];
    }

    /** @return array{string, string, string} Effective URL, content type, and body bytes. */
    private function directFetch(string $url, ToolContext $context): array
    {
        $effectiveUrl = $url;
        $started = ($this->now)();
        $response = $this->client->request('GET', $url, [
            'headers' => ['User-Agent' => self::USER_AGENT], 'timeout' => self::TIMEOUT, 'read_timeout' => self::TIMEOUT, 'stream' => true,
            'allow_redirects' => ['protocols' => ['http', 'https'], 'on_redirect' => static function (
                RequestInterface $request,
                ResponseInterface $response,
                UriInterface $uri,
            ) use (&$effectiveUrl): void {
                $effectiveUrl = (string) $uri;
            }],
        ]);
        $stream = $response->getBody();
        $body = '';
        try {
            while (!$stream->eof() && strlen($body) < self::MAX_BYTES) {
                if ($context->cancellationSignal?->isCancelled() || ($this->now)() - $started > self::TIMEOUT) {
                    throw new \RuntimeException('Web fetch was cancelled or exceeded its deadline.');
                }
                $chunk = $stream->read(min(65_536, self::MAX_BYTES - strlen($body)));
                if ($chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
        } finally {
            $stream->close();
        }

        return [$effectiveUrl, $response->getHeaderLine('content-type'), $body];
    }

    private static function posixCommand(string $url): string
    {
        $command = <<<'SH'
f=$(mktemp -t strands-web-fetch.XXXXXX) || exit 1
trap 'rm -f "$f"' 0
curl -sSL -g --fail --proto '=http,https' --proto-redir '=http,https' --max-time TIMEOUT -A AGENT -o "$f" -w '%{content_type}\n%{url_effective}\n' -- URL && head -c MAX_BYTES "$f" | base64
SH;

        return strtr($command, ['TIMEOUT' => (string) self::TIMEOUT, 'MAX_BYTES' => (string) self::MAX_BYTES,
            'AGENT' => PosixShell::shellQuote(self::USER_AGENT), 'URL' => PosixShell::shellQuote($url)]);
    }

    private static function powerShellCommand(string $url): string
    {
        $command = <<<'PS'
$f = Join-Path ([IO.Path]::GetTempPath()) "strands-web-fetch-$([guid]::NewGuid())"
$s = 127
try {
    $curl = if ($IsLinux -or $IsMacOS) { 'curl' } else { 'curl.exe' }
    & (Get-Command $curl -CommandType Application -ErrorAction Stop).Source -sSL -g --fail --proto '=http,https' --proto-redir '=http,https' --max-time TIMEOUT -A 'AGENT' -o $f --stderr "$f.err" -w '%{content_type}\n%{url_effective}\n' -- URL
    $s = $LASTEXITCODE
    if ($s -eq 0) {
        $in = [IO.File]::OpenRead($f)
        try { $b = (New-Object IO.BinaryReader $in).ReadBytes([Math]::Min($in.Length, MAX_BYTES)) } finally { $in.Dispose() }
        [Convert]::ToBase64String($b)
    } elseif (Test-Path -LiteralPath "$f.err") { [Console]::Error.Write([IO.File]::ReadAllText("$f.err")) }
} catch { if ($s -eq 0) { $s = 1 }; [Console]::Error.Write($_.Exception.Message) }
Remove-Item -Force -LiteralPath $f, "$f.err" -ErrorAction SilentlyContinue
exit $s
PS;

        return strtr($command, ['TIMEOUT' => (string) self::TIMEOUT, 'MAX_BYTES' => (string) self::MAX_BYTES,
            'AGENT' => self::USER_AGENT, 'URL' => "'" . str_replace("'", "''", $url) . "'"]);
    }

    private static function text(string $contentType, string $bytes): string
    {
        if (preg_match('/charset=["\']?([\w.-]+)/i', $contentType, $match) === 1 && function_exists('mb_convert_encoding')) {
            try {
                $converted = mb_convert_encoding($bytes, 'UTF-8', $match[1]);
                if ($converted !== false) {
                    $bytes = $converted;
                }
            } catch (\ValueError) {
                // Unknown charsets use the same UTF-8 decoder as an unspecified charset.
            }
        }
        $text = (new Utf8Decoder())->decode($bytes, final: true);
        if (str_contains(strtolower($contentType), 'html')) {
            $text = preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $text) ?? $text;
            $text = preg_replace('~<[^>]+>~s', ' ', $text) ?? $text;
            $text = trim(preg_replace('/[ \t]+/', ' ', $text) ?? $text);
            $text = preg_replace('/\n\s*\n\s*\n+/', "\n\n", $text) ?? $text;
        }
        preg_match('/\A.{0,' . self::MAX_CHARS . '}/us', $text, $match);

        return $match[0] ?? '';
    }
}
