<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Mcp\McpClosableTransport;
use Strands\Mcp\McpNotificationTransport;
use Strands\Mcp\McpServerNotificationTransport;
use Strands\Mcp\McpTransport;

/**
 * A fake MCP transport that can also surface server-pushed notifications.
 *
 * Notifications queued with {@see self::queueNotification()} are returned by
 * {@see self::drainNotifications()} once the next scripted response is
 * consumed, mirroring how a streamable HTTP transport tees events that arrive
 * alongside a response.
 */
final class NotifyingMcpTransport implements
    McpTransport,
    McpNotificationTransport,
    McpClosableTransport,
    McpServerNotificationTransport
{
    /** @var list<array{method: string, params: array<string, mixed>}> */
    public array $requests = [];

    /** @var list<array{method: string, params: array<string, mixed>}> */
    public array $notifications = [];

    /** @var list<array{method: string, params: array<string, mixed>}> */
    private array $pending = [];

    public int $closeCalls = 0;

    /** @var (callable(string, array<string, mixed>): void)|null */
    private $onRequest = null;

    /** @param array<string, array<string, mixed>|list<array<string, mixed>>> $responses */
    public function __construct(private array $responses)
    {
    }

    /** @param callable(string, array<string, mixed>): void|null $onRequest */
    public function withOnRequest(?callable $onRequest): self
    {
        $this->onRequest = $onRequest;

        return $this;
    }

    /** @param array<string, mixed> $params */
    public function queueNotification(string $method, array $params = []): self
    {
        $this->pending[] = ['method' => $method, 'params' => $params];

        return $this;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function request(string $method, array $params = []): array
    {
        $this->requests[] = ['method' => $method, 'params' => $params];

        if ($this->onRequest !== null) {
            ($this->onRequest)($method, $params);
        }

        if (!array_key_exists($method, $this->responses)) {
            throw new \RuntimeException(
                sprintf('No MCP response for %s.', $method),
            );
        }

        return $this->nextResponse($method);
    }

    /** @param array<string, mixed> $params */
    public function notify(string $method, array $params = []): void
    {
        $this->notifications[] = ['method' => $method, 'params' => $params];
    }

    public function close(): void
    {
        $this->closeCalls++;
    }

    /** @return list<array{method: string, params: array<string, mixed>}> */
    public function drainNotifications(): array
    {
        $drained = $this->pending;
        $this->pending = [];

        return $drained;
    }

    /** @return array<string, mixed> */
    private function nextResponse(string $method): array
    {
        $response = $this->responses[$method];
        if (
            array_is_list($response) &&
            $response !== [] &&
            isset($response[0]) &&
            is_array($response[0])
        ) {
            $next = array_shift($response);
            $this->responses[$method] = $response;
            if (!is_array($next)) {
                throw new \RuntimeException(
                    sprintf('Invalid queued MCP response for %s.', $method),
                );
            }

            /** @var array<string, mixed> $next */
            return $next;
        }

        /** @var array<string, mixed> $response */
        return $response;
    }
}
