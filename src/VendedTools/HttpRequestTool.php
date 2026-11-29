<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\TimeoutException;
use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Uri;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\CooperativeHttpHandler;
use Strands\Runtime\CancellationBridge;
use Strands\Runtime\CancellationScope;
use Strands\Sandbox\Internal\Utf8Decoder;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolName;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

final readonly class HttpRequestTool implements Tool
{
    public const string DESCRIPTION = 'Make an HTTP request and return the status, headers, and response text.';
    public const float DEFAULT_TIMEOUT = 30.0;
    private const array METHODS = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS'];

    private ClientInterface $client;
    private ?float $defaultTimeout;

    public function __construct(
        ?ClientInterface $client = null,
        private string $name = 'http_request',
        private string $description = self::DESCRIPTION,
    ) {
        ToolName::assertValid($name);
        $this->client = $client ?? new Client([
            'handler' => HandlerStack::create(new CooperativeHttpHandler()),
            'allow_redirects' => false,
        ]);
        $this->defaultTimeout = $client === null ? self::DEFAULT_TIMEOUT : null;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec($this->name(), $this->description(), [
            'type' => 'object',
            'required' => ['method', 'url'],
            'properties' => [
                'url' => ['type' => 'string', 'format' => 'uri'],
                'method' => ['type' => 'string', 'enum' => self::METHODS],
                'headers' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                'body' => ['type' => 'string'],
                'timeout' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Request timeout in seconds.'],
            ],
        ]);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        yield from [];
        $input = is_array($context->toolUse->input) ? $context->toolUse->input : [];
        $bridge = null;
        $cancellation = CancellationScope::current();
        try {
            [$method, $uri, $options] = $this->requestArguments($input);
            if ($context->cancellationSignal !== null) {
                $bridge = new CancellationBridge($context->cancellationSignal);
                $signal = $bridge->cancellation();
                $cancellation = $cancellation === null ? $signal : new CompositeCancellation($signal, $cancellation);
            }
            $request = fn (): array => $this->request($method, $uri, $options, $cancellation);
            $response = $cancellation === null ? $request() : CancellationScope::run($cancellation, $request);

            return new ToolResultBlock($context->toolUse->toolUseId, 'success', [new JsonBlock($response)]);
        } catch (CancelledException) {
            $message = 'Request cancelled.';
        } catch (HttpException | GuzzleException | StreamException | \InvalidArgumentException | \RuntimeException $error) {
            $message = $cancellation?->isRequested() ? 'Request cancelled.' : self::errorMessage($error);
        } finally {
            $bridge?->close();
        }

        return new ToolResultBlock($context->toolUse->toolUseId, 'error', [new TextBlock($message)]);
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{string, Uri, array<string, mixed>}
     */
    private function requestArguments(array $input): array
    {
        $url = $input['url'] ?? null;
        if (!is_string($url) || $url === '') {
            throw new \InvalidArgumentException('An HTTP or HTTPS URL is required.');
        }
        $uri = new Uri($url);
        if (!in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '') {
            throw new \InvalidArgumentException('An absolute HTTP or HTTPS URL with a host is required.');
        }
        $method = $input['method'] ?? 'GET';
        if (!is_string($method) || !in_array(strtoupper($method), self::METHODS, true)) {
            throw new \InvalidArgumentException('Unsupported HTTP method.');
        }
        $headers = $input['headers'] ?? [];
        if (!is_array($headers)) {
            throw new \InvalidArgumentException('HTTP headers must be a map of names to strings.');
        }
        foreach ($headers as $name => $values) {
            if (!is_string($name) || (!is_string($values) && !self::stringList($values))) {
                throw new \InvalidArgumentException('HTTP headers must have string names and string values.');
            }
        }
        $options = ['http_errors' => false, 'stream' => true, 'headers' => $headers];
        $body = $input['body'] ?? null;
        if (is_array($body)) {
            $options['json'] = $body;
        } elseif (is_string($body)) {
            $options['body'] = $body;
        } elseif ($body !== null) {
            throw new \InvalidArgumentException('HTTP request body must be text or JSON.');
        }
        $timeout = $input['timeout'] ?? $this->defaultTimeout;
        if ($timeout !== null) {
            if ((!is_float($timeout) && !is_int($timeout)) || !is_finite((float) $timeout) || $timeout <= 0) {
                throw new \InvalidArgumentException('HTTP request timeout must be finite and positive.');
            }
            $options['timeout'] = $this->effectiveTimeout((float) $timeout);
            $options['read_timeout'] = min($options['timeout'], $this->clientTimeout('read_timeout') ?? $options['timeout']);
        }

        return [strtoupper($method), $uri, $options];
    }

    private static function stringList(mixed $values): bool
    {
        return is_array($values) && array_is_list($values) && array_all($values, static fn (mixed $value): bool => is_string($value));
    }

    private function effectiveTimeout(float $requested): float
    {
        $limit = $this->clientTimeout('timeout') ?? $this->clientTimeout('read_timeout') ?? $this->clientTimeout('connect_timeout');

        return $limit === null ? $requested : min($requested, $limit);
    }

    private function clientTimeout(string $option): ?float
    {
        $limit = $this->client->getConfig($option);

        return (is_float($limit) || is_int($limit)) && is_finite((float) $limit) && $limit > 0 ? (float) $limit : null;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{status: int, statusText: string, headers: array<string, string>|\stdClass, body: string}
     */
    private function request(string $method, Uri $uri, array $options, ?Cancellation $cancellation): array
    {
        $cancellation?->throwIfRequested();
        $response = $this->client->request($method, $uri, $options);
        $stream = $response->getBody();
        try {
            $status = $response->getStatusCode();
            $reason = $response->getReasonPhrase();
            $cancellation?->throwIfRequested();
            if ($status >= 400) {
                throw new \RuntimeException(sprintf('HTTP %d %s: %s %s', $status, $reason, $method, $uri));
            }
            $body = '';
            while (true) {
                $chunk = $stream->read(65_536);
                $cancellation?->throwIfRequested();
                if ($chunk === '') {
                    if (!$stream->eof()) {
                        throw new \RuntimeException('The HTTP response body could not be read before the timeout.');
                    }
                    break;
                }
                $body .= $chunk;
            }
        } finally {
            $stream->close();
        }
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode("\n", $values);
        }

        return [
            'status' => $status,
            'statusText' => $reason,
            'headers' => $headers === [] ? new \stdClass() : $headers,
            'body' => self::decodeText($body, $response->getHeaderLine('content-type')),
        ];
    }

    private static function decodeText(string $body, string $contentType): string
    {
        if (
            preg_match('/charset\s*=\s*["\']?([\w.-]+)/i', $contentType, $match) === 1
            && !in_array(strtolower($match[1]), ['utf-8', 'utf8'], true)
            && function_exists('mb_convert_encoding')
        ) {
            try {
                $converted = mb_convert_encoding($body, 'UTF-8', $match[1]);
                if ($converted !== false) {
                    return $converted;
                }
            } catch (\ValueError) {
                // An unknown encoding label falls back to UTF-8 decoding.
            }
        }

        return (new Utf8Decoder())->decode($body, final: true);
    }

    private static function errorMessage(\Throwable $error): string
    {
        if ($error instanceof TooManyRedirectsException) {
            return 'Too many redirects: ' . $error->getMessage();
        }
        if (
            $error instanceof TimeoutException || $error->getPrevious() instanceof TimeoutException ||
            (($error instanceof ConnectException || $error instanceof RequestException) && ($error->getHandlerContext()['errno'] ?? null) === 28)
        ) {
            return 'Request timed out: ' . $error->getMessage();
        }

        return $error instanceof GuzzleException || $error instanceof HttpException || $error instanceof StreamException
            ? 'Request failed: ' . $error->getMessage()
            : $error->getMessage();
    }
}
