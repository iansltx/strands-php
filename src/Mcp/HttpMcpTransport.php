<?php

declare(strict_types=1);

namespace Strands\Mcp;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Strands\Support\Json;

class HttpMcpTransport implements McpTransport, McpNotificationTransport, McpClosableTransport
{
    private ClientInterface $client;

    private int $nextId = 1;

    /** @param array<string, string> $headers */
    public function __construct(
        private readonly string $endpoint,
        ?ClientInterface $client = null,
        private readonly array $headers = [],
        private readonly int $timeoutSeconds = 30,
        private readonly string $acceptHeader = 'application/json',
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

        $this->client = $client ?? new Client();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function request(string $method, array $params = []): array
    {
        if ($method === '') {
            throw new \InvalidArgumentException('MCP JSON-RPC method must not be empty.');
        }

        $id = $this->nextId++;
        $response = $this->sendJsonRpc([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => (object) $params,
        ]);

        if (isset($response['error']) && is_array($response['error'])) {
            $this->throwProtocolError($response['error']);
        }

        $result = $response['result'] ?? [];

        if (!is_array($result)) {
            throw new \UnexpectedValueException('MCP JSON-RPC result must be an object.');
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    /** @param array<string, mixed> $params */
    public function notify(string $method, array $params = []): void
    {
        if ($method === '') {
            throw new \InvalidArgumentException('MCP JSON-RPC notification method must not be empty.');
        }

        $this->sendJsonRpc([
            'jsonrpc' => '2.0',
            'method' => $method,
            'params' => (object) $params,
        ], expectsBody: false);
    }

    public function close(): void
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function sendJsonRpc(array $payload, bool $expectsBody = true): array
    {
        $response = $this->client->request('POST', $this->endpoint, [
            'headers' => $this->requestHeaders(),
            'body' => Json::encode($payload),
            'http_errors' => false,
            'timeout' => $this->timeoutSeconds,
        ]);

        if ($response->getStatusCode() >= 400) {
            throw new \RuntimeException(sprintf('MCP HTTP request failed with status %d.', $response->getStatusCode()));
        }

        $body = (string) $response->getBody();
        if (!$expectsBody && trim($body) === '') {
            return [];
        }

        if (trim($body) === '') {
            throw new \RuntimeException('MCP HTTP response body was empty.');
        }

        return $this->decodeResponseBody($response, $body);
    }

    /** @return array<string, string> */
    protected function requestHeaders(): array
    {
        return array_replace(
            [
                'Accept' => $this->acceptHeader,
                'Content-Type' => 'application/json',
            ],
            $this->headers,
        );
    }

    /** @return array<string, mixed> */
    private function decodeResponseBody(ResponseInterface $response, string $body): array
    {
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        $trimmed = ltrim($body);
        if (
            str_contains($contentType, 'text/event-stream') ||
            str_starts_with($trimmed, 'data:') ||
            str_starts_with($trimmed, 'event:')
        ) {
            return $this->decodeSseBody($body);
        }

        return Json::decodeObject($body);
    }

    /** @return array<string, mixed> */
    private function decodeSseBody(string $body): array
    {
        $dataLines = [];
        $events = preg_split("/\r?\n/", $body);
        if ($events === false) {
            throw new \RuntimeException('MCP SSE response could not be split into lines.');
        }

        foreach ($events as $line) {
            $line = rtrim($line, "\r");
            if ($line === '') {
                if ($dataLines !== []) {
                    return Json::decodeObject(implode("\n", $dataLines));
                }

                continue;
            }

            if (str_starts_with($line, 'data:')) {
                $value = ltrim(substr($line, 5));
                if ($value === '[DONE]') {
                    break;
                }

                $dataLines[] = $value;
            }
        }

        if ($dataLines !== []) {
            return Json::decodeObject(implode("\n", $dataLines));
        }

        throw new \RuntimeException('MCP SSE response did not contain a data event.');
    }

    /** @param array<string, mixed> $error */
    private function throwProtocolError(array $error): never
    {
        $code = $error['code'] ?? 0;
        if (!is_int($code)) {
            $code = 0;
        }

        $message = $error['message'] ?? 'MCP JSON-RPC request failed.';
        if (!is_string($message) || $message === '') {
            $message = 'MCP JSON-RPC request failed.';
        }

        throw new McpProtocolException($code, $message, $error['data'] ?? null);
    }
}
