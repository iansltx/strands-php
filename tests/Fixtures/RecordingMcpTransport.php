<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Mcp\McpClosableTransport;
use Strands\Mcp\McpNotificationTransport;
use Strands\Mcp\McpTransport;

final class RecordingMcpTransport implements
    McpTransport,
    McpNotificationTransport,
    McpClosableTransport
{
    /** @var list<array{method: string, params: array<string, mixed>}> */
    public array $requests = [];

    /** @var list<array{method: string, params: array<string, mixed>}> */
    public array $notifications = [];

    public int $closeCalls = 0;

    /** @param array<string, array<string, mixed>|list<array<string, mixed>>> $responses */
    public function __construct(private array $responses)
    {
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function request(string $method, array $params = []): array
    {
        $this->requests[] = ["method" => $method, "params" => $params];

        if (!array_key_exists($method, $this->responses)) {
            throw new \RuntimeException(
                sprintf("No MCP response for %s.", $method),
            );
        }

        return $this->nextResponse($method);
    }

    /** @param array<string, mixed> $params */
    public function notify(string $method, array $params = []): void
    {
        $this->notifications[] = ["method" => $method, "params" => $params];
    }

    public function close(): void
    {
        $this->closeCalls++;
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
                    sprintf("Invalid queued MCP response for %s.", $method),
                );
            }

            /** @var array<string, mixed> $next */
            return $next;
        }

        /** @var array<string, mixed> $response */
        return $response;
    }
}
