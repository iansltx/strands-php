<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Process\Process;
use Amp\Sync\LocalMutex;
use Amp\TimeoutCancellation;
use Strands\Support\Json;

use function Amp\async;

final class StdioMcpTransport implements
    McpTransport,
    McpNotificationTransport,
    McpClosableTransport,
    McpRequestOptionsTransport,
    McpNotificationListenerTransport,
    McpElicitationTransport
{
    private const int MAX_FRAME_BYTES = 64 * 1024 * 1024;

    private readonly LocalMutex $writes;
    private ?Process $process = null;
    private ?McpConnectionException $connectionError = null;
    private int $nextId = 1;
    private int $generation = 0;
    private ?McpElicitationHandler $elicitationHandler = null;
    /** @var list<string> */
    private readonly array $arguments;

    private readonly McpPendingRequests $pending;

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $notifications = [];
    /** @var (\Closure(): void)|null */
    private ?\Closure $notificationListener = null;

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    public function __construct(
        private readonly string $command,
        array $arguments = [],
        private readonly array $environment = [],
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
        $this->writes = new LocalMutex();
        $this->pending = new McpPendingRequests();
    }

    public function request(string $method, array $params = []): array
    {
        return $this->requestWithOptions($method, $params, new McpRequestOptions($this->timeoutSeconds * 1_000));
    }

    public function setElicitationHandler(?McpElicitationHandler $handler): void
    {
        $this->elicitationHandler = $handler;
    }

    public function requestWithOptions(string $method, array $params, McpRequestOptions $options): array
    {
        if ($method === '') {
            throw new \InvalidArgumentException('MCP JSON-RPC method must not be empty.');
        }
        if ($options->cancellation?->isCancelled()) {
            throw new McpRequestCancelledException('The MCP request was cancelled.');
        }
        $deadline = new McpResponseDeadline($options);
        $cancellation = $deadline->cancellation();
        $id = $this->nextId++;
        try {
            $process = $this->start($cancellation);
            $metadata = $params['_meta'] ?? null;
            $progress = is_array($metadata) ? ($metadata['progressToken'] ?? null) : null;
            $reply = $this->pending->open($id, $deadline, $progress, $options);
            $this->writeFrame($process, [
                'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => McpWireMessage::parameters($method, $params),
            ], $cancellation);
            try {
                $message = $reply->await($cancellation);
                $cancellation->throwIfRequested();
            } catch (CancelledException $error) {
                if ($options->cancellation?->isCancelled()) {
                    $this->cancelRemote($process, $id);
                }
                throw $error;
            }
            if ($options->cancellation?->isCancelled()) {
                $this->cancelRemote($process, $id);
                throw new McpRequestCancelledException('The MCP request was cancelled.');
            }
        } catch (CancelledException $error) {
            if ($options->cancellation?->isCancelled()) {
                throw new McpRequestCancelledException('The MCP request was cancelled.', previous: $error);
            }
            throw new McpConnectionException('Timed out waiting for MCP stdio response.', previous: $error);
        } finally {
            $this->pending->remove($id);
            $deadline->close();
        }
        if (is_array($message['error'] ?? null)) {
            $error = $message['error'];
            $code = $error['code'] ?? null;
            $detail = $error['message'] ?? null;
            throw new McpProtocolException(
                is_int($code) ? $code : 0,
                is_string($detail) && $detail !== '' ? $detail : 'MCP JSON-RPC request failed.',
                $error['data'] ?? null,
            );
        }

        $result = $message['result'] ?? [];
        if (!is_array($result)) {
            throw new \UnexpectedValueException('MCP JSON-RPC result must be an object.');
        }

        /** @var array<string, mixed> $result */
        return $method === 'server/discover' ? McpInitializeResult::withDiscoveredIdentity($result, $message) : $result;
    }

    public function notify(string $method, array $params = []): void
    {
        if ($method === '') {
            throw new \InvalidArgumentException('MCP JSON-RPC notification method must not be empty.');
        }
        $deadline = new TimeoutCancellation($this->timeoutSeconds);
        $process = $this->start($deadline);
        $this->writeFrame($process, [
            'jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params,
        ], $deadline);
    }

    public function drainNotifications(): array
    {
        $notifications = $this->notifications;
        $this->notifications = [];

        return $notifications;
    }

    public function setNotificationListener(?\Closure $listener): void
    {
        $this->notificationListener = $listener;
        $stdout = $this->process?->getStdout();
        if ($listener === null) {
            $stdout?->unreference();
        } else {
            $stdout?->reference();
        }
        if ($this->notifications !== [] && $listener !== null) {
            $listener();
        }
    }

    public function close(): void
    {
        $this->generation++;
        $previous = $this->process;
        $this->process = null;
        $this->connectionError = null;
        $this->notifications = [];
        $this->pending->fail(new McpConnectionException('Connection to the MCP server was closed.'));
        if ($previous !== null) {
            $previous->getStdin()->close();
            $previous->getStdout()->close();
            $previous->getStderr()->close();
            $previous->kill();
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function start(Cancellation $cancellation): Process
    {
        $lock = $this->writes->acquire();
        try {
            $cancellation->throwIfRequested();
            if ($this->connectionError !== null) {
                throw $this->connectionError;
            }
            if ($this->process !== null) {
                if (!$this->process->isRunning()) {
                    throw new McpConnectionException('Connection to the MCP server was closed.');
                }
                return $this->process;
            }
            $generation = $this->generation;
            try {
                $process = Process::start([$this->command, ...$this->arguments], $this->workingDirectory, $this->environment, cancellation: $cancellation);
            } catch (\Throwable $error) {
                $cancellation->throwIfRequested();
                throw new McpConnectionException('Unable to start the MCP stdio process.', previous: $error);
            }
            if ($generation !== $this->generation) {
                $process->kill();
                throw new McpConnectionException('Connection to the MCP server was closed.');
            }
            $this->process = $process;
        } finally {
            $lock->release();
        }
        $this->readContinuously($process);
        $stderr = $process->getStderr();
        $stderr->unreference();
        async(static function () use ($stderr): void {
            while ($stderr->read() !== null) {
                // The protocol is on stdout, but the server must be free to write diagnostics.
            }
        })->ignore();

        return $process;
    }

    private function readContinuously(Process $process): void
    {
        $owner = \WeakReference::create($this);
        $stdout = $process->getStdout();
        if ($this->notificationListener === null) {
            $stdout->unreference();
        }
        async(static function () use ($owner, $process, $stdout): void {
            $buffer = '';
            try {
                while (($chunk = $stdout->read(limit: 8192)) !== null) {
                    $buffer .= $chunk;
                    while (($newline = strpos($buffer, "\n")) !== false) {
                        if ($newline > self::MAX_FRAME_BYTES) {
                            throw new \UnexpectedValueException('MCP stdio frame is too large.');
                        }
                        $line = substr($buffer, 0, $newline);
                        $buffer = substr($buffer, $newline + 1);
                        $transport = $owner->get();
                        if ($transport === null || $transport->process !== $process) {
                            return;
                        }
                        if (trim($line) !== '') {
                            $transport->receive($process, Json::decodeObject($line));
                        }
                        unset($transport);
                    }
                    if (strlen($buffer) > self::MAX_FRAME_BYTES) {
                        throw new \UnexpectedValueException('MCP stdio frame is too large.');
                    }
                }
                $failure = new McpConnectionException('Connection to the MCP server was closed.');
            } catch (\Throwable $error) {
                $failure = new McpConnectionException('The MCP stdio connection failed while reading a frame.', previous: $error);
            }
            $transport = $owner->get();
            if ($transport !== null && $transport->process === $process) {
                $transport->connectionError = $failure;
                $transport->pending->fail($failure);
            }
        })->ignore();
    }

    /** @param array<string, mixed> $message */
    private function receive(Process $process, array $message): void
    {
        $method = $message['method'] ?? null;
        if (is_string($method)) {
            if (array_key_exists('id', $message)) {
                $handler = $this->elicitationHandler;
                async(function () use ($process, $message, $handler): void {
                    if ($this->process !== $process) {
                        return;
                    }
                    $timeout = new TimeoutCancellation($this->timeoutSeconds);
                    $this->writeFrame($process, McpWireMessage::legacyReply($message, $handler), $timeout);
                })->ignore();
                return;
            }
            $params = $message['params'] ?? [];
            if (is_array($params)) {
                /** @var array<string, mixed> $params */
                $this->receiveNotification($method, $params);
            }
            return;
        }
        $this->pending->resolve($message);
    }

    /** @param array<string, mixed> $params */
    private function receiveNotification(string $method, array $params): void
    {
        if ($this->pending->subscriptionNotification($method, $params)) {
            return;
        }
        if ($method === 'notifications/progress' && $this->pending->progress($params)) {
            return;
        }
        $wasEmpty = $this->notifications === [];
        $this->notifications[] = ['method' => $method, 'params' => $params];
        if ($wasEmpty && $this->notificationListener !== null) {
            ($this->notificationListener)();
        }
    }

    /** @param array<string, mixed> $payload */
    private function writeFrame(Process $process, array $payload, Cancellation $cancellation): void
    {
        $frame = Json::encode($payload) . "\n";
        if (strlen($frame) > self::MAX_FRAME_BYTES + 1) {
            throw new \InvalidArgumentException('MCP stdio frame is too large.');
        }
        $lock = $this->writes->acquire();
        try {
            $cancellation->throwIfRequested();
            if ($process !== $this->process) {
                throw new McpConnectionException('Connection to the MCP server was closed.');
            }
            $write = async(static fn () => $process->getStdin()->write($frame));
            try {
                $write->await($cancellation);
            } catch (CancelledException $error) {
                // A partially written JSON frame makes subsequent requests ambiguous.
                $this->close();
                $write->ignore();
                throw $error;
            } catch (\Throwable $error) {
                throw new McpConnectionException('Failed to write MCP stdio message.', previous: $error);
            }
        } finally {
            $lock->release();
        }
    }

    private function cancelRemote(Process $process, int $id): void
    {
        try {
            $this->writeFrame($process, [
                'jsonrpc' => '2.0', 'method' => 'notifications/cancelled',
                'params' => ['requestId' => $id, 'reason' => TransportMcpClient::CANCELLED_REASON],
            ], new TimeoutCancellation(0.25));
        } catch (\Throwable) {
            // Remote cancellation is best effort.
        }
    }
}
