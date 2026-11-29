<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\TimeoutCancellation;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Revolt\EventLoop;
use Strands\Support\Json;
use Strands\Support\ServerSentEvents;

use function Amp\async;

/** The MCP 2024-11-05 transport uses a GET stream and a server-advertised POST endpoint. */
final class SseMcpTransport extends HttpMcpTransport
{
    private readonly McpPendingRequests $pending;
    private ?DeferredCancellation $stream = null;

    /** @var Future<string>|null */
    private ?Future $destination = null;

    private ?McpConnectionException $failure = null;

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $incoming = [];

    /** @param array<string, string> $headers */
    public function __construct(
        string $endpoint,
        ?ClientInterface $client = null,
        array $headers = [],
        int $timeoutSeconds = 30,
        ?McpOAuthCredentials $credentials = null,
    ) {
        parent::__construct(
            $endpoint,
            $client,
            $headers,
            $timeoutSeconds,
            'text/event-stream',
            $credentials,
        );
        $this->pending = new McpPendingRequests();
    }

    public function drainNotifications(): array
    {
        $notifications = $this->incoming;
        $this->incoming = [];

        return $notifications;
    }

    public function close(): void
    {
        $stream = $this->stream;
        $this->stream = null;
        $this->destination = null;
        $this->failure = null;
        $this->incoming = [];
        $this->pending->fail(new McpConnectionException('The MCP SSE connection was closed.'));
        $stream?->cancel();
        parent::close();
    }

    public function __destruct()
    {
        $this->close();
    }

    protected function transmit(array $payload, ?int $requestId, bool $expectsBody, McpRequestOptions $options): array
    {
        if ($options->cancellation?->isCancelled()) {
            throw new McpRequestCancelledException('The MCP request was cancelled.');
        }
        $deadline = new McpResponseDeadline($options);
        $active = null;
        $endpoint = null;
        try {
            $this->assertStreamHealthy();
            $target = $this->destination ?? $this->startStream();
            $active = $this->stream?->getCancellation() ?? throw new McpConnectionException('The MCP SSE connection was closed.');
            $cancellation = new CompositeCancellation($active, $deadline->cancellation());
            $endpoint = $target->await($cancellation);
            $this->assertStreamHealthy();
            $reply = null;
            if ($expectsBody && $requestId !== null) {
                $metadata = ((array) ($payload['params'] ?? []))['_meta'] ?? [];
                $reply = $this->pending->open($requestId, $deadline, ((array) $metadata)['progressToken'] ?? null, $options);
            }
            $this->post($endpoint, $payload, $options->headers, $cancellation);
            $result = $reply?->await($cancellation) ?? [];
            $cancellation->throwIfRequested();
            if ($options->cancellation?->isCancelled()) {
                throw new McpRequestCancelledException('The MCP request was cancelled.');
            }

            return $result;
        } catch (\Throwable $error) {
            if ($options->cancellation?->isCancelled()) {
                if ($active !== null && !$active->isRequested() && $endpoint !== null && $requestId !== null) {
                    $this->cancelRequest($endpoint, $requestId);
                }
                throw new McpRequestCancelledException('The MCP request was cancelled.', previous: $error);
            }
            if ($this->failure !== null) {
                throw $this->failure;
            }
            if ($active?->isRequested()) {
                throw new McpConnectionException('The MCP SSE connection was closed.', previous: $error);
            }
            if ($deadline->cancellation()->isRequested()) {
                throw new McpConnectionException('Timed out waiting for MCP SSE response.', previous: $error);
            }
            throw $error;
        } finally {
            if ($requestId !== null) {
                $this->pending->remove($requestId);
            }
            $deadline->close();
        }
    }

    /** @return Future<string> */
    private function startStream(): Future
    {
        $headers = $this->requestHeaders();
        $client = $this->client;
        $url = $this->endpoint;
        $timeout = $this->timeoutSeconds;
        $owner = \WeakReference::create($this);
        $ready = new DeferredFuture();
        $stream = $this->stream = new DeferredCancellation();
        $stop = $stream->getCancellation();
        $startup = EventLoop::delay($timeout, static fn () => $stream->cancel());
        $this->destination = $ready->getFuture();
        async(static function () use ($owner, $client, $url, $headers, $timeout, $ready, $stop, $startup): void {
            $failure = new McpConnectionLostException('The MCP SSE connection ended.');
            $body = null;
            try {
                $response = self::sendHttp($client, 'GET', $url, [
                    'headers' => $headers, 'stream' => true, 'http_errors' => false,
                    'allow_redirects' => false, 'timeout' => 0, 'connect_timeout' => $timeout,
                ], $stop);
                $body = $response->getBody();
                if ($response->getStatusCode() !== 200 || !str_contains(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream')) {
                    throw new McpConnectionException('MCP SSE GET did not return an event stream.');
                }
                foreach (ServerSentEvents::events(self::readChunks($body, $stop)) as $event) {
                    $transport = $owner->get();
                    if ($transport === null || $transport->stream?->getCancellation() !== $stop) {
                        return;
                    }
                    if ($event['event'] === 'endpoint' && !$ready->isComplete()) {
                        $ready->complete(self::resolveEndpoint($url, $event['data']));
                        EventLoop::cancel($startup);
                    } elseif ($event['event'] === null || $event['event'] === 'message') {
                        $transport->receive(Json::decodeObject($event['data']), $stop);
                    }
                    unset($transport);
                }
            } catch (\Throwable $error) {
                $failure = $error instanceof McpConnectionException ? $error
                    : new McpConnectionLostException('The MCP SSE stream failed.', previous: $error);
            } finally {
                EventLoop::cancel($startup);
                $body?->close();
                if (!$ready->isComplete()) {
                    $ready->getFuture()->ignore();
                    $ready->error($failure);
                }
                $transport = $owner->get();
                if ($transport !== null && $transport->stream?->getCancellation() === $stop) {
                    $transport->failure = $failure;
                    $transport->pending->fail($failure);
                }
            }
        })->ignore();

        return $this->destination;
    }

    private function assertStreamHealthy(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    private static function resolveEndpoint(string $base, string $target): string
    {
        $origin = new Uri($base);
        $endpoint = UriResolver::resolve($origin, new Uri($target));
        if (
            $target === '' || $origin->getScheme() !== $endpoint->getScheme() ||
            $origin->getHost() !== $endpoint->getHost() || $origin->getPort() !== $endpoint->getPort() ||
            $origin->getUserInfo() !== $endpoint->getUserInfo()
        ) {
            throw new McpConnectionException('MCP SSE advertised a POST endpoint outside its origin.');
        }

        return (string) $endpoint->withFragment('');
    }

    /** @param array<string, mixed> $message */
    private function receive(array $message, Cancellation $stream): void
    {
        $method = $message['method'] ?? null;
        if (!is_string($method)) {
            $this->pending->resolve($message);
            return;
        }
        if (array_key_exists('id', $message)) {
            $response = ['jsonrpc' => '2.0', 'id' => $message['id']];
            if ($method === 'ping') {
                $response['result'] = (object) [];
            } else {
                $response['error'] = ['code' => -32601, 'message' => 'Method not found: ' . $method];
            }
            $destination = $this->destination;
            async(function () use ($response, $destination, $stream): void {
                $timeout = new CompositeCancellation($stream, new TimeoutCancellation($this->timeoutSeconds));
                if ($destination !== null) {
                    $this->post($destination->await($timeout), $response, [], $timeout);
                }
            })->ignore();
            return;
        }
        $params = $message['params'] ?? [];
        if (is_array($params)) {
            /** @var array<string, mixed> $params */
            if ($method === 'notifications/progress' && $this->pending->progress($params)) {
                return;
            }
            $this->incoming[] = ['method' => $method, 'params' => $params];
        }
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, string> $headers
     */
    private function post(string $endpoint, array $message, array $headers, Cancellation $cancellation): void
    {
        $response = self::sendHttp($this->client, 'POST', $endpoint, [
            'headers' => self::mergeHeaders($this->requestHeaders(), $headers),
            'body' => Json::encode($message),
            'stream' => true, 'http_errors' => false, 'allow_redirects' => false,
        ], $cancellation);
        $response->getBody()->close();
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new McpConnectionException(sprintf('MCP SSE POST failed with status %d.', $response->getStatusCode()));
        }
    }

    private function cancelRequest(string $endpoint, int $requestId): void
    {
        try {
            $this->post($endpoint, [
                'jsonrpc' => '2.0', 'method' => 'notifications/cancelled',
                'params' => ['requestId' => $requestId, 'reason' => TransportMcpClient::CANCELLED_REASON],
            ], [], new TimeoutCancellation(0.25));
        } catch (\Throwable) {
            // Remote cancellation is best effort.
        }
    }
}
