<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Support\Json;

final class StdioMcpTransport implements McpTransport, McpNotificationTransport, McpClosableTransport, McpRequestOptionsTransport
{
    /** @var list<string> */
    private readonly array $arguments;

    /** @var array<string, string> */
    private readonly array $environment;

    /** @var array<int, mixed> */
    private array $pipes = [];

    private mixed $process = null;

    private int $nextId = 1;

    private ?int $requestTimeoutMilliseconds = null;

    private ?float $requestDeadline = null;

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    public function __construct(
        private readonly string $command,
        array $arguments = [],
        array $environment = [],
        private readonly ?string $workingDirectory = null,
        private readonly int $timeoutSeconds = 30,
    ) {
        if ($command === '') {
            throw new \InvalidArgumentException('MCP stdio command must not be empty.');
        }

        if ($timeoutSeconds < 1) {
            throw new \InvalidArgumentException('MCP stdio timeout must be at least one second.');
        }

        foreach ($arguments as $argument) {
            if (!is_string($argument)) {
                throw new \InvalidArgumentException('MCP stdio command arguments must be strings.');
            }
        }

        foreach ($environment as $name => $value) {
            if ($name === '' || $value === '') {
                throw new \InvalidArgumentException('MCP stdio environment entries must be non-empty strings.');
            }
        }

        $this->arguments = array_values($arguments);
        $this->environment = $environment;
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

        $this->start();
        $id = $this->nextId++;
        $this->writeJson([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => (object) $params,
        ]);

        while (true) {
            $message = $this->readJson();
            if (($message['id'] ?? null) !== $id) {
                continue;
            }

            if (isset($message['error']) && is_array($message['error'])) {
                $this->throwProtocolError($message['error']);
            }

            $result = $message['result'] ?? [];

            if (!is_array($result)) {
                throw new \UnexpectedValueException('MCP JSON-RPC result must be an object.');
            }

            /** @var array<string, mixed> $result */
            return $result;
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function requestWithOptions(string $method, array $params, McpRequestOptions $options): array
    {
        $previous = $this->requestTimeoutMilliseconds;
        $previousDeadline = $this->requestDeadline;
        $this->requestTimeoutMilliseconds = $options->timeoutMilliseconds;
        $this->requestDeadline = microtime(true) + $options->timeoutMilliseconds / 1_000;
        try {
            return $this->request($method, $params);
        } finally {
            $this->requestTimeoutMilliseconds = $previous;
            $this->requestDeadline = $previousDeadline;
        }
    }

    /** @param array<string, mixed> $params */
    public function notify(string $method, array $params = []): void
    {
        if ($method === '') {
            throw new \InvalidArgumentException('MCP JSON-RPC notification method must not be empty.');
        }

        $this->start();
        $this->writeJson([
            'jsonrpc' => '2.0',
            'method' => $method,
            'params' => (object) $params,
        ]);
    }

    public function close(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $this->pipes = [];

        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        $this->process = null;
    }

    private function start(): void
    {
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running'] === true) {
                return;
            }

            $this->close();
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $command = array_merge([$this->command], $this->arguments);
        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
            $this->workingDirectory,
            $this->environment !== [] ? $this->environment : null,
        );

        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to start MCP stdio process.');
        }

        foreach ([0, 1, 2] as $index) {
            if (!isset($pipes[$index]) || !is_resource($pipes[$index])) {
                throw new \RuntimeException('MCP stdio process did not expose expected pipes.');
            }

            stream_set_blocking($pipes[$index], false);
        }

        $this->process = $process;
        /** @var array<int, resource> $pipes */
        $this->pipes = $pipes;
    }

    /** @param array<string, mixed> $payload */
    private function writeJson(array $payload): void
    {
        if (!isset($this->pipes[0]) || !is_resource($this->pipes[0])) {
            throw new \RuntimeException('MCP stdio stdin is not available.');
        }

        $json = Json::encode($payload);
        $frame = 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json;
        $written = fwrite($this->pipes[0], $frame);
        if ($written === false || $written < strlen($frame)) {
            throw new McpConnectionException('Failed to write MCP stdio frame.');
        }

        fflush($this->pipes[0]);
    }

    /** @return array<string, mixed> */
    private function readJson(): array
    {
        if (!isset($this->pipes[1]) || !is_resource($this->pipes[1])) {
            throw new \RuntimeException('MCP stdio stdout is not available.');
        }

        $deadline = $this->requestDeadline ?? microtime(true) + ($this->requestTimeoutMilliseconds === null
                    ? $this->timeoutSeconds : $this->requestTimeoutMilliseconds / 1_000);
        $contentLength = null;
        while (true) {
            $line = $this->readLine($this->pipes[1], $deadline);
            if ($line === '') {
                break;
            }

            $parts = explode(':', $line, 2);
            if (count($parts) === 2 && strtolower(trim($parts[0])) === 'content-length') {
                $contentLength = (int) trim($parts[1]);
            }
        }

        if ($contentLength === null || $contentLength < 0) {
            throw new \RuntimeException('MCP stdio response did not include a valid Content-Length header.');
        }

        return Json::decodeObject($this->readBytes($this->pipes[1], $contentLength, $deadline));
    }

    /** @param resource $stream */
    private function readLine($stream, float $deadline): string
    {
        $line = '';
        while (true) {
            $this->assertBeforeDeadline($deadline);
            $char = fgetc($stream);
            if ($char === false) {
                // A closed pipe means the server dropped the connection: surface
                // it now rather than spinning until the request timeout expires.
                if (feof($stream)) {
                    throw new McpConnectionException(
                        'Connection to the MCP server was closed.',
                    );
                }

                usleep(1_000);
                continue;
            }

            if ($char === "\n") {
                return rtrim($line, "\r");
            }

            $line .= $char;
        }
    }

    /** @param resource $stream */
    private function readBytes($stream, int $length, float $deadline): string
    {
        $body = '';
        while (strlen($body) < $length) {
            $this->assertBeforeDeadline($deadline);
            $chunk = fread($stream, max(1, $length - strlen($body)));
            if ($chunk === false || $chunk === '') {
                if (feof($stream)) {
                    throw new McpConnectionException(
                        'Connection to the MCP server was closed.',
                    );
                }

                usleep(1_000);
                continue;
            }

            $body .= $chunk;
        }

        return $body;
    }

    private function assertBeforeDeadline(float $deadline): void
    {
        if (microtime(true) > $deadline) {
            throw new McpConnectionException('Timed out waiting for MCP stdio response.');
        }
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
