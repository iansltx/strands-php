<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Strands\Models\CooperativeHttpHandler;
use Strands\Models\CooperativeResponseBody;
use Strands\Support\Json;
use Strands\Support\ServerSentEvents;

use function Amp\async;
use function Amp\delay;

class HttpMcpTransport implements
    McpTransport,
    McpNotificationTransport,
    McpClosableTransport,
    McpNotificationListenerTransport,
    McpRequestOptionsTransport,
    McpElicitationTransport
{
    protected readonly ClientInterface $client;
    private readonly ?McpOAuthTokenProvider $tokenProvider;
    private int $nextId = 1;
    private ?string $sessionId = null;
    private ?string $protocolVersion = null;
    protected ?McpElicitationHandler $elicitationHandler = null;
    private ?DeferredCancellation $notificationStream = null;

    /** @var array<int, DeferredCancellation> */
    private array $requests = [];

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $notifications = [];
    /** @var (\Closure(): void)|null */
    private ?\Closure $notificationListener = null;

    /** @param array<string, string> $headers */
    public function __construct(
        protected readonly string $endpoint,
        ?ClientInterface $client = null,
        private readonly array $headers = [],
        protected readonly int $timeoutSeconds = 30,
        private readonly string $acceptHeader = 'application/json, text/event-stream',
        ?McpOAuthCredentials $credentials = null,
    ) {
        if ($endpoint === '') {
            throw new \InvalidArgumentException('MCP HTTP endpoint must not be empty.');
        }
        if ($timeoutSeconds < 1) {
            throw new \InvalidArgumentException('MCP HTTP timeout must be at least one second.');
        }
        foreach ($headers as $name => $value) {
            if ($name === '' || $value === '') {
                throw new \InvalidArgumentException('MCP HTTP headers must use non-empty string names and values.');
            }
        }
        $this->client = $client ?? new Client(['handler' => HandlerStack::create(new CooperativeHttpHandler())]);
        $this->tokenProvider = $credentials === null ? null : new McpOAuthTokenProvider($this->endpoint, $credentials, $this->client);
    }

    public function drainNotifications(): array
    {
        $drained = $this->notifications;
        $this->notifications = [];

        return $drained;
    }

    public function setElicitationHandler(?McpElicitationHandler $handler): void
    {
        $this->elicitationHandler = $handler;
    }

    public function setNotificationListener(?\Closure $listener): void
    {
        $this->notificationListener = $listener;
        if ($this->notifications !== [] && $listener !== null) {
            $listener();
        }
    }

    /** @internal Start the standalone HTTP SSE stream for an initialized legacy session. */
    public function listenForNotifications(): void
    {
        if ($this->sessionId === null || $this->protocolVersion === McpClientConfig::MODERN_PROTOCOL_VERSION || $this->notificationStream !== null) {
            return;
        }

        $stream = $this->notificationStream = new DeferredCancellation();
        $owner = \WeakReference::create($this);
        $client = $this->client;
        $endpoint = $this->endpoint;
        $timeout = $this->timeoutSeconds;
        async(static function () use ($owner, $stream, $client, $endpoint, $timeout): void {
            $cursor = null;
            $stopping = $stream->getCancellation();
            try {
                for ($attempt = 0; $attempt < 3 && !$stopping->isRequested(); ++$attempt) {
                    $body = null;
                    try {
                        $transport = $owner->get();
                        if ($transport === null || $transport->notificationStream !== $stream) {
                            return;
                        }
                        $options = new McpRequestOptions($timeout * 1_000);
                        $headers = self::mergeHeaders($transport->rpcHeaders([], $options), ['Accept' => 'text/event-stream']);
                        unset($transport);
                        if ($cursor !== null) {
                            $headers = self::mergeHeaders($headers, ['Last-Event-ID' => $cursor]);
                        }
                        $response = self::sendHttp($client, 'GET', $endpoint, [
                            'headers' => $headers, 'http_errors' => false, 'allow_redirects' => false, 'stream' => true,
                            'connect_timeout' => $timeout, 'timeout' => 0,
                        ], $stopping);
                        $body = $response->getBody();
                        if ($response->getStatusCode() !== 200 || !str_contains(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream')) {
                            return;
                        }
                        foreach (ServerSentEvents::events(self::readChunks($body, $stopping)) as $event) {
                            $transport = $owner->get();
                            if ($transport === null || $transport->notificationStream !== $stream) {
                                return;
                            }
                            if ($event['id'] !== null && $event['id'] !== $cursor) {
                                $cursor = $event['id'] === '' ? null : $event['id'];
                                $attempt = 0;
                            }
                            if ($event['data'] !== '' && $event['data'] !== '[DONE]') {
                                $transport->receiveStandaloneNotification(Json::decodeObject($event['data']), $options, $stopping);
                            }
                            unset($transport);
                        }
                    } catch (\Throwable) {
                        // Resume when the peer supplied a cursor for its event stream.
                    } finally {
                        $body?->close();
                    }
                    if ($cursor === null || $stopping->isRequested()) {
                        return;
                    }
                    delay(0.1 * ($attempt + 1), cancellation: $stopping);
                }
            } finally {
                $transport = $owner->get();
                if ($transport !== null && $transport->notificationStream === $stream) {
                    $transport->notificationStream = null;
                }
            }
        })->ignore();
    }

    /** @param array<string, mixed> $packet */
    private function receiveStandaloneNotification(array $packet, McpRequestOptions $options, Cancellation $stopping): void
    {
        $method = $packet['method'] ?? null;
        $params = $packet['params'] ?? [];
        if (is_string($method) && !array_key_exists('id', $packet) && is_array($params)) {
            $this->pushNotification($method, $params);
        } elseif ($method === 'ping' && array_key_exists('id', $packet)) {
            $this->respondToServer($packet, $options, $stopping);
        }
    }

    public function request(string $method, array $params = []): array
    {
        return $this->requestRpc($method, $params, null);
    }

    public function requestWithOptions(string $method, array $params, McpRequestOptions $options): array
    {
        return $this->requestRpc($method, $params, $options);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function requestRpc(string $method, array $params, ?McpRequestOptions $options): array
    {
        if ($method === '') {
            throw new \InvalidArgumentException('MCP JSON-RPC method must not be empty.');
        }
        $id = $this->nextId++;
        $payload = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => McpWireMessage::parameters($method, $params)];
        $response = $options === null ? $this->sendJsonRpc($payload, $id) : $this->transmit($payload, $id, true, $options);
        if (array_key_exists('id', $response) && $response['id'] !== $id) {
            throw new McpProtocolException(-32603, 'MCP HTTP response ID did not match its request.');
        }
        if (isset($response['error']) && is_array($response['error'])) {
            $this->throwProtocolError($response['error']);
        }
        $result = $response['result'] ?? [];
        if (!is_array($result)) {
            throw new \UnexpectedValueException('MCP JSON-RPC result must be an object.');
        }
        /** @var array<string, mixed> $result */
        return $method === 'server/discover' ? McpInitializeResult::withDiscoveredIdentity($result, $response) : $result;
    }

    public function notify(string $method, array $params = []): void
    {
        if ($method === '') {
            throw new \InvalidArgumentException('MCP JSON-RPC notification method must not be empty.');
        }
        $this->sendJsonRpc(['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params], expectsBody: false);
    }

    public function close(): void
    {
        $this->notificationStream?->cancel();
        $this->notificationStream = null;
        $session = $this->sessionId;
        $version = $this->protocolVersion;
        $this->sessionId = $this->protocolVersion = null;
        $this->notifications = [];
        foreach ($this->requests as $request) {
            $request->cancel();
        }
        if ($session !== null) {
            try {
                $headers = $this->requestHeaders();
                $headers = self::mergeHeaders($headers, ['Mcp-Session-Id' => $session]);
                if ($version !== null) {
                    $headers = self::mergeHeaders($headers, ['Mcp-Protocol-Version' => $version]);
                }
                $this->client->request('DELETE', $this->endpoint, [
                    'headers' => $headers, 'http_errors' => false, 'allow_redirects' => false,
                    'timeout' => min(1.0, $this->timeoutSeconds),
                ])->getBody()->close();
            } catch (\Throwable) {
                // Legacy servers may ignore or reject explicit session termination.
            }
        }
    }

    public function __destruct()
    {
        $this->notificationStream?->cancel();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function sendJsonRpc(array $payload, ?int $requestId = null, bool $expectsBody = true): array
    {
        return $this->transmit($payload, $requestId, $expectsBody, new McpRequestOptions($this->timeoutSeconds * 1_000));
    }

    /** @return array<string, string> */
    protected function requestHeaders(): array
    {
        $headers = ['Accept' => $this->acceptHeader, 'Content-Type' => 'application/json'];
        return self::mergeHeaders($headers, $this->tokenProvider?->authorizationHeaders() ?? [], $this->headers);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function transmit(array $payload, ?int $requestId, bool $expectsBody, McpRequestOptions $options): array
    {
        if ($options->cancellation?->isCancelled()) {
            throw new McpRequestCancelledException('The MCP request was cancelled.');
        }
        $deadline = new McpResponseDeadline($options);
        $shutdown = new DeferredCancellation();
        $slot = spl_object_id($shutdown);
        $this->requests[$slot] = $shutdown;
        $stop = $shutdown->getCancellation();
        $cancellation = new CompositeCancellation($deadline->cancellation(), $stop);
        $body = null;
        $sent = false;
        $headerValues = [];
        try {
            $headers = $this->rpcHeaders($payload, $options);
            $session = $this->sessionId;
            $headerValues = array_change_key_case($headers);
            $cancellation->throwIfRequested();
            $subscription = $options->toolListSubscription;
            $transportTimeout = $options->maxTotalTimeoutMilliseconds
                ?? ($options->resetTimeoutOnProgress || $subscription !== null ? 0 : $options->timeoutMilliseconds);
            $readOptions = $subscription === null ? ['read_timeout' => $options->timeoutMilliseconds / 1_000] : [];
            $sent = true;
            $response = self::sendHttp($this->client, 'POST', $this->endpoint, [
                'headers' => $headers, 'body' => Json::encode($payload), 'http_errors' => false,
                'allow_redirects' => false, 'stream' => true,
                'timeout' => $transportTimeout / 1_000,
                'connect_timeout' => $options->timeoutMilliseconds / 1_000,
            ] + $readOptions, $cancellation);
            $body = $response->getBody();
            $status = $response->getStatusCode();
            if ($status === 404 && $session !== null && ($headerValues['mcp-session-id'] ?? null) === $session) {
                if ($session === $this->sessionId) {
                    $this->sessionId = $this->protocolVersion = null;
                }
                throw new McpConnectionLostException('The MCP HTTP session expired.');
            }
            if ($status < 200 || $status >= 300) {
                if (($payload['method'] ?? null) === 'server/discover' && in_array($status, [400, 404, 405, 406, 415, 422], true)) {
                    throw new McpProtocolException(-32601, sprintf('MCP HTTP server does not accept discovery (status %d).', $status));
                }
                throw new \RuntimeException(sprintf('MCP HTTP request failed with status %d.', $status));
            }
            $legacy = ($headerValues['mcp-protocol-version'] ?? null) !== McpClientConfig::MODERN_PROTOCOL_VERSION;
            $packet = $this->readPacket($response, $body, $payload, $requestId, $expectsBody, $legacy, $options, $deadline, $cancellation);
            $cancellation->throwIfRequested();
            if ($options->cancellation?->isCancelled()) {
                throw new McpRequestCancelledException('The MCP request was cancelled.');
            }
            if (($payload['method'] ?? null) === 'initialize' && !isset($packet['error']) && ($packet['id'] ?? $requestId) === $requestId) {
                $this->acceptSession($packet, $response);
            }

            return $packet;
        } catch (\Throwable $error) {
            if ($stop->isRequested()) {
                throw new McpConnectionException('The MCP HTTP connection was closed.', previous: $error);
            }
            if ($options->cancellation?->isCancelled()) {
                if ($sent && $requestId !== null && ($headerValues['mcp-protocol-version'] ?? null) !== McpClientConfig::MODERN_PROTOCOL_VERSION) {
                    $body?->close();
                    $body = null;
                    $this->cancelRemote($requestId);
                }
                throw new McpRequestCancelledException('The MCP request was cancelled.', previous: $error);
            }
            if ($deadline->cancellation()->isRequested()) {
                throw new McpConnectionException('Timed out waiting for MCP HTTP response.', previous: $error);
            }
            if ($error instanceof GuzzleException) {
                throw new McpConnectionException('The MCP HTTP request failed.', previous: $error);
            }
            throw $error;
        } finally {
            $body?->close();
            $deadline->close();
            unset($this->requests[$slot]);
        }
    }

    /** @param array<string, mixed> $options */
    protected static function sendHttp(
        ClientInterface $client,
        string $method,
        string $endpoint,
        array $options,
        Cancellation $cancellation,
    ): ResponseInterface {
        $cancellation->throwIfRequested();
        $promise = $client->requestAsync($method, $endpoint, $options);
        $subscription = $cancellation->subscribe($promise->cancel(...));
        try {
            $response = $promise->wait();
            if ($cancellation->isRequested() && $response instanceof ResponseInterface) {
                $response->getBody()->close();
            }
            $cancellation->throwIfRequested();
        } finally {
            $cancellation->unsubscribe($subscription);
        }
        if (!$response instanceof ResponseInterface) {
            throw new McpConnectionException('The MCP HTTP client did not return a response.');
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function rpcHeaders(array $payload, McpRequestOptions $options): array
    {
        $headers = $this->requestHeaders();
        $routing = [];
        $method = $payload['method'] ?? null;
        $params = (array) ($payload['params'] ?? []);
        $meta = $params['_meta'] ?? null;
        $explicit = ((array) $meta)['io.modelcontextprotocol/protocolVersion'] ?? null;
        $version = is_string($explicit) ? $explicit : $this->protocolVersion;
        if ($version !== null && $method !== 'initialize') {
            $routing['Mcp-Protocol-Version'] = $version;
        }
        if ($this->sessionId !== null && $method !== 'initialize') {
            $routing['Mcp-Session-Id'] = $this->sessionId;
        }
        if (is_string($method) && ($method === 'server/discover' || $version === McpClientConfig::MODERN_PROTOCOL_VERSION)) {
            $routing['Mcp-Method'] = $method;
            $name = match ($method) {
                'tools/call', 'prompts/get' => $params['name'] ?? null,
                'resources/read' => $params['uri'] ?? null,
                default => null,
            };
            if (is_string($name)) {
                $routing['Mcp-Name'] = McpTaskHeaders::encode($name);
            }
        }

        return self::mergeHeaders($headers, $routing, $options->headers);
    }

    /**
     * @param array<string, string> ...$sets
     * @return array<string, string>
     */
    protected static function mergeHeaders(array ...$sets): array
    {
        $headers = [];
        $names = [];
        foreach ($sets as $set) {
            foreach ($set as $name => $value) {
                $key = strtolower($name);
                if (isset($names[$key])) {
                    unset($headers[$names[$key]]);
                }
                $names[$key] = $name;
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function readPacket(
        ResponseInterface $response,
        StreamInterface $body,
        array $payload,
        ?int $requestId,
        bool $expectsBody,
        bool $legacy,
        McpRequestOptions $options,
        McpResponseDeadline $deadline,
        Cancellation $cancellation,
    ): array {
        if (str_contains(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream')) {
            $chunks = self::readChunks($body, $cancellation);
        } else {
            $raw = '';
            foreach (self::readChunks($body, $cancellation) as $chunk) {
                $raw .= $chunk;
                if (strlen($raw) > ServerSentEvents::MAX_EVENT_BYTES) {
                    throw new \UnexpectedValueException('MCP HTTP response is too large.');
                }
            }
            $raw = trim($raw);
            if ($raw === '') {
                if (!$expectsBody) {
                    return [];
                }
                throw new \RuntimeException('MCP HTTP response body was empty.');
            }
            if (!str_starts_with($raw, 'data:') && !str_starts_with($raw, 'event:')) {
                return Json::decodeObject($raw);
            }
            $chunks = [$raw];
        }
        $params = (array) ($payload['params'] ?? []);
        $meta = $params['_meta'] ?? null;
        $token = ((array) $meta)['progressToken'] ?? null;
        foreach (ServerSentEvents::events($chunks) as $event) {
            if ($event['data'] === '[DONE]') {
                break;
            }
            $packet = Json::decodeObject($event['data']);
            $method = $packet['method'] ?? null;
            if (is_string($method) && array_key_exists('id', $packet)) {
                if ($legacy && $requestId !== null) {
                    $this->respondToServer($packet, $options, $cancellation);
                }
            } elseif (is_string($method)) {
                $data = $packet['params'] ?? [];
                if (is_array($data)) {
                    /** @var array<string, mixed> $data */
                    if ($options->toolListSubscription !== null && $requestId !== null) {
                        $options->toolListSubscription->receive($requestId, $method, $data, $deadline);
                    } elseif (McpToolListSubscription::subscriptionId($data) === null) {
                        $this->receiveNotification($method, $data, $token, $options, $deadline);
                    }
                }
            } elseif ($requestId === null || ($packet['id'] ?? null) === $requestId) {
                return $packet;
            }
        }
        if (!$expectsBody) {
            return [];
        }
        throw new McpConnectionLostException('MCP SSE response did not contain a matching data event.');
    }

    /** @param array<string, mixed> $packet */
    private function respondToServer(array $packet, McpRequestOptions $options, Cancellation $cancellation): void
    {
        $reply = McpWireMessage::legacyReply($packet, $this->elicitationHandler);
        $response = self::sendHttp($this->client, 'POST', $this->endpoint, [
            'headers' => $this->rpcHeaders($reply, $options),
            'body' => Json::encode($reply),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => $options->timeoutMilliseconds / 1_000,
        ], $cancellation);
        $response->getBody()->close();
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new McpConnectionException('MCP server rejected a client response with status ' . $status . '.');
        }
    }

    /** @return \Generator<int, string> */
    protected static function readChunks(StreamInterface $body, Cancellation $cancellation): \Generator
    {
        while (true) {
            $cancellation->throwIfRequested();
            $chunk = $body instanceof CooperativeResponseBody ? $body->readWithCancellation(8192, $cancellation) : $body->read(8192);
            if ($chunk === '') {
                if ($body->eof()) {
                    return;
                }
                throw new McpConnectionException('The MCP HTTP body stopped producing data.');
            }
            yield $chunk;
        }
    }

    /** @param array<string, mixed> $params */
    private function receiveNotification(
        string $method,
        array $params,
        mixed $token,
        McpRequestOptions $options,
        McpResponseDeadline $deadline,
    ): void {
        $progress = $params['progress'] ?? null;
        if ($method === 'notifications/progress' && $token !== null) {
            if (($params['progressToken'] ?? null) !== $token || !(is_float($progress) || is_int($progress))) {
                return;
            }
            $deadline->progress();
            if ($options->onProgress !== null) {
                ($options->onProgress)($params);
                return;
            }
        }
        $this->pushNotification($method, $params);
    }

    /** @param array<string, mixed> $params */
    protected function pushNotification(string $method, array $params): void
    {
        $wasEmpty = $this->notifications === [];
        $this->notifications[] = ['method' => $method, 'params' => $params];
        if ($wasEmpty && $this->notificationListener !== null) {
            ($this->notificationListener)();
        }
    }

    /** @param array<string, mixed> $message */
    private function acceptSession(array $message, ResponseInterface $response): void
    {
        $session = $response->getHeaderLine('Mcp-Session-Id');
        if ($session !== '' && preg_match('/\A[\x21-\x7e]+\z/', $session) !== 1) {
            throw new McpProtocolException(-32603, 'MCP HTTP returned an invalid session identifier.');
        }
        $result = $message['result'] ?? null;
        $version = is_array($result) ? ($result['protocolVersion'] ?? null) : null;
        $this->protocolVersion = is_string($version) && $version !== '' ? $version : null;
        $this->sessionId = $session === '' ? null : $session;
    }

    private function cancelRemote(int $id): void
    {
        try {
            $this->transmit([
                'jsonrpc' => '2.0', 'method' => 'notifications/cancelled',
                'params' => ['requestId' => $id, 'reason' => TransportMcpClient::CANCELLED_REASON],
            ], null, false, new McpRequestOptions(250));
        } catch (\Throwable) {
            // Remote cancellation is best effort.
        }
    }

    /** @param array<string, mixed> $error */
    private function throwProtocolError(array $error): never
    {
        $code = $error['code'] ?? null;
        $message = $error['message'] ?? null;

        throw new McpProtocolException(
            is_int($code) ? $code : 0,
            is_string($message) && $message !== '' ? $message : 'MCP JSON-RPC request failed.',
            $error['data'] ?? null,
        );
    }
}
