<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Support\Json;

final class StdioMcpTransport implements McpTransport, McpNotificationTransport, McpClosableTransport, McpRequestOptionsTransport, McpServerNotificationTransport
{
    /** @var list<string> */
    private readonly array $arguments;

    /** @var array<string, string> */
    private readonly array $environment;

    /** @var array<int, mixed> */
    private array $pipes = [];

    private mixed $process = null;

    private int $nextId = 1;


    private ?float $requestDeadline = null;

    private string $readBuffer = '';

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $notifications = [];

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
            if (isset($message['method']) && is_string($message['method'])) {
                $this->handleServerMessage($message);
                continue;
            }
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
        $previousDeadline = $this->requestDeadline;
        $this->requestDeadline = microtime(true) + $options->timeoutMilliseconds / 1_000;
        try {
            return $this->request($method, $params);
        } finally {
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

    /** @return list<array{method: string, params: array<string, mixed>}> */
    public function drainNotifications(): array
    {
        $notifications = $this->notifications;
        $this->notifications = [];
        return $notifications;
    }

    public function close(): void
    {
        $this->readBuffer = '';
        $this->notifications = [];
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

        $frame = Json::encode($payload) . "\n";
        $offset = 0;
        $deadline = $this->requestDeadline ?? microtime(true) + $this->timeoutSeconds;
        while ($offset < strlen($frame)) {
            $this->assertBeforeDeadline($deadline);
            $written = fwrite($this->pipes[0], substr($frame, $offset));
            if ($written === false) {
                throw new McpConnectionException('Failed to write MCP stdio message.');
            }
            if ($written === 0) {
                usleep(1_000);
                continue;
            }
            $offset += $written;
        }
        fflush($this->pipes[0]);
    }

    /** @return array<string, mixed> */
    private function readJson(): array
    {
        if (!isset($this->pipes[1]) || !is_resource($this->pipes[1])) {
            throw new \RuntimeException('MCP stdio stdout is not available.');
        }

        $deadline = $this->requestDeadline ?? microtime(true) + $this->timeoutSeconds;
        while (true) {
            $this->assertBeforeDeadline($deadline);
            $newline = strpos($this->readBuffer, "\n");
            if ($newline !== false) {
                $line = substr($this->readBuffer, 0, $newline);
                $this->readBuffer = substr($this->readBuffer, $newline + 1);
                if (trim($line) === '') {
                    continue;
                }
                return Json::decodeObject($line);
            }
            $chunk = fread($this->pipes[1], 8192);
            if ($chunk === false || $chunk === '') {
                if (feof($this->pipes[1])) {
                    throw new McpConnectionException('Connection to the MCP server was closed.');
                }
                usleep(1_000);
                continue;
            }
            $this->readBuffer .= $chunk;
        }
    }

    /** @param array<string, mixed> $message */
    private function handleServerMessage(array $message): void
    {
        $method = $message['method'];
        $params = $message['params'] ?? [];
        if (!is_string($method) || !is_array($params)) {
            throw new \UnexpectedValueException('Invalid MCP stdio server message.');
        }
        if (!array_key_exists('id', $message)) {
            /** @var array<string, mixed> $params */
            $this->notifications[] = ['method' => $method, 'params' => $params];
            return;
        }
        // Server requests have their own ID namespace, including IDs equal to
        // our in-flight request. Never mistake them for its response or leave
        // an unsupported request unanswered while the server waits on us.
        $reply = ['jsonrpc' => '2.0', 'id' => $message['id']];
        if ($method === 'ping') {
            $reply['result'] = (object) [];
        } else {
            $reply['error'] = ['code' => -32601, 'message' => 'Method not found: ' . $method];
        }
        $this->writeJson($reply);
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
