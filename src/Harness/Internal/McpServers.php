<?php

declare(strict_types=1);

namespace Strands\Harness\Internal;

use Strands\Harness\Config;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\SseMcpTransport;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;

/** @internal */
final class McpServers
{
    /** @return list<TransportMcpClient> */
    public static function load(string|\stdClass $config): array
    {
        if (is_string($config)) {
            $config = self::readFile($config);
        }
        $clients = [];
        foreach (get_object_vars($config) as $name => $server) {
            if (!$server instanceof \stdClass) {
                throw new \InvalidArgumentException('Invalid MCP configuration for ' . $name . '.');
            }
            $timeout = $server->requestTimeoutSeconds ?? 30;
            $timeout = is_int($timeout) ? $timeout : 30;
            $command = $server->command ?? null;
            $url = $server->url ?? null;
            if (is_string($command)) {
                $rawArgs = $server->args ?? [];
                $directory = $server->cwd ?? null;
                $transport = new StdioMcpTransport(
                    $command,
                    is_array($rawArgs) ? array_values(array_filter($rawArgs, is_string(...))) : [],
                    self::strings($server->env ?? null),
                    is_string($directory) ? $directory : null,
                    $timeout,
                );
            } elseif (is_string($url)) {
                $headers = self::strings($server->headers ?? null);
                $transport = ($server->type ?? null) === 'sse'
                    ? new SseMcpTransport($url, headers: $headers, timeoutSeconds: $timeout)
                    : new HttpMcpTransport($url, headers: $headers, timeoutSeconds: $timeout);
            } else {
                throw new \InvalidArgumentException('MCP server ' . $name . ' requires a command or URL.');
            }
            $clientConfig = new McpClientConfig(
                serverName: (string) $name,
                toolNamePrefix: preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $name),
                requestTimeoutSeconds: $timeout,
                continueOnError: true,
            );
            $clients[] = new TransportMcpClient($transport, $clientConfig);
        }

        return $clients;
    }

    private static function readFile(string $path): \stdClass
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \InvalidArgumentException('Cannot read MCP server configuration from ' . $path . '.');
        }
        $parsed = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        $options = Config::define(['mcpServers' => $parsed])->toOptions(dirname($path));
        $servers = $options->toArray()['mcpServers'] ?? null;

        return $servers instanceof \stdClass ? $servers : new \stdClass();
    }

    /** @return array<string, string> */
    private static function strings(mixed $raw): array
    {
        $strings = [];
        if ($raw instanceof \stdClass) {
            foreach (get_object_vars($raw) as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $strings[$key] = $value;
                }
            }
        }

        return $strings;
    }
}
