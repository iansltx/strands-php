<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpConfigLoader;
use Strands\Mcp\SseMcpTransport;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Support\Json;

final class McpConfigLoaderTest extends TestCase
{
    public function testResolvesFlatStdioConfigAndInterpolatesEnvironment(): void
    {
        self::setEnvironment("MCP_CONFIG_LOADER_COMMAND", "php");
        self::setEnvironment("MCP_CONFIG_LOADER_TOKEN", "secret-token");
        self::setEnvironment("MCP_CONFIG_LOADER_WORKDIR", "workspace");

        $configs = McpConfigLoader::resolve([
            "filesystem" => [
                "command" => '${MCP_CONFIG_LOADER_COMMAND}',
                "args" => ["--token", '${env:MCP_CONFIG_LOADER_TOKEN}'],
                "env" => ["MCP_TOKEN" => '${MCP_CONFIG_LOADER_TOKEN}'],
                "cwd" => '/tmp/${env:MCP_CONFIG_LOADER_WORKDIR}',
                "requestTimeoutSeconds" => 5,
                "resetTimeoutOnProgress" => true,
                "maxTotalRequestSeconds" => 12,
                "toolNamePrefix" => "fs_",
                "tasksConfig" => [
                    "ttlMilliseconds" => 1_000,
                    "pollTimeoutSeconds" => 2,
                    "pollIntervalMilliseconds" => 3,
                    "createMethod" => "tasks/create",
                    "getMethod" => "tasks/read",
                    "resultMethod" => "tasks/result",
                ],
            ],
            "disabled" => [
                "disabled" => true,
                "command" => "ignored",
            ],
        ]);

        self::assertSame(["filesystem"], array_keys($configs));
        $config = $configs["filesystem"];
        self::assertSame("filesystem", $config->name);
        self::assertInstanceOf(StdioMcpTransport::class, $config->transport);
        self::assertSame("filesystem", $config->clientConfig->serverName);
        self::assertSame("fs_", $config->clientConfig->toolNamePrefix);
        self::assertSame(5, $config->clientConfig->requestTimeoutSeconds);
        self::assertTrue($config->clientConfig->resetTimeoutOnProgress);
        self::assertSame(12, $config->clientConfig->maxTotalRequestSeconds);
        self::assertNotNull($config->clientConfig->taskExecution);
        self::assertSame(
            1_000,
            $config->clientConfig->taskExecution->ttlMilliseconds,
        );
        self::assertSame(
            2,
            $config->clientConfig->taskExecution->pollTimeoutSeconds,
        );
        self::assertSame(
            3,
            $config->clientConfig->taskExecution->pollIntervalMilliseconds,
        );
        self::assertSame(
            "tasks/create",
            $config->clientConfig->taskExecution->createMethod,
        );
        self::assertSame(
            "tasks/read",
            $config->clientConfig->taskExecution->getMethod,
        );
        self::assertSame(
            "tasks/result",
            $config->clientConfig->taskExecution->resultMethod,
        );

        self::assertSame(
            "php",
            self::readPrivateProperty($config->transport, "command"),
        );
        self::assertSame(
            ["--token", "secret-token"],
            self::readPrivateProperty($config->transport, "arguments"),
        );
        self::assertSame(
            "/tmp/workspace",
            self::readPrivateProperty($config->transport, "workingDirectory"),
        );
        self::assertSame(
            5,
            self::readPrivateProperty($config->transport, "timeoutSeconds"),
        );

        $environment = self::readPrivateProperty(
            $config->transport,
            "environment",
        );
        self::assertIsArray($environment);
        self::assertSame("secret-token", $environment["MCP_TOKEN"]);
    }

    public function testLoadsWrappedHttpAndSseObjectConfig(): void
    {
        self::setEnvironment("MCP_CONFIG_LOADER_ROUTE", "rpc");
        self::setEnvironment("MCP_CONFIG_LOADER_TOKEN", "header-token");

        $config = (object) [
            "mcpServers" => (object) [
                "api" => (object) [
                    "url" => 'https://example.test/${MCP_CONFIG_LOADER_ROUTE}',
                    "headers" => (object) [
                        "Authorization" =>
                            'Bearer ${env:MCP_CONFIG_LOADER_TOKEN}',
                    ],
                    "timeoutSeconds" => 7,
                    "startup_timeout" => 15,
                    "auto_reconnect" => true,
                ],
                "events" => (object) [
                    "transport" => "sse",
                    "url" => "https://example.test/sse",
                    "headers" => (object) [
                        "X-Test" => "yes",
                    ],
                ],
            ],
        ];

        $clients = McpConfigLoader::load($config);

        self::assertSame(["api", "events"], array_keys($clients));
        self::assertInstanceOf(TransportMcpClient::class, $clients["api"]);
        self::assertInstanceOf(TransportMcpClient::class, $clients["events"]);
        self::assertSame("api", $clients["api"]->config->serverName);
        self::assertSame(7, $clients["api"]->config->requestTimeoutSeconds);
        self::assertSame(15, $clients["api"]->config->startupTimeoutSeconds);
        self::assertTrue($clients["api"]->config->autoReconnect);

        $http = self::readPrivateProperty($clients["api"], "transport");
        $sse = self::readPrivateProperty($clients["events"], "transport");
        self::assertInstanceOf(HttpMcpTransport::class, $http);
        self::assertInstanceOf(SseMcpTransport::class, $sse);
        self::assertSame(
            "https://example.test/rpc",
            self::readPrivateProperty($http, "endpoint"),
        );
        self::assertSame(
            ["Authorization" => "Bearer header-token"],
            self::readPrivateProperty($http, "headers"),
        );
        self::assertSame(
            "https://example.test/sse",
            self::readPrivateProperty($sse, "endpoint"),
        );
        self::assertSame(
            ["X-Test" => "yes"],
            self::readPrivateProperty($sse, "headers"),
        );
    }

    public function testLoadsMcpServersJsonFileAndSkipsContinueOnErrorFailures(): void
    {
        $path = tempnam(sys_get_temp_dir(), "strands-mcp-config-");
        self::assertIsString($path);

        try {
            file_put_contents(
                $path,
                Json::encode([
                    "mcpServers" => [
                        "docs" => [
                            "transport" => "streamable-http",
                            "url" => "https://docs.example.test/mcp",
                        ],
                        "broken" => [
                            "transport" => "http",
                            "continueOnError" => true,
                        ],
                        "off" => [
                            "disabled" => true,
                            "transport" => "not-a-real-transport",
                        ],
                    ],
                ]),
            );

            $configs = McpConfigLoader::resolve($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        self::assertSame(["docs"], array_keys($configs));
        self::assertInstanceOf(
            HttpMcpTransport::class,
            $configs["docs"]->transport,
        );
        self::assertSame(
            "https://docs.example.test/mcp",
            self::readPrivateProperty($configs["docs"]->transport, "endpoint"),
        );
    }

    public function testThrowsWhenReferencedEnvironmentVariableIsMissing(): void
    {
        self::unsetEnvironment("MCP_CONFIG_LOADER_MISSING");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Environment variable "MCP_CONFIG_LOADER_MISSING" is not set.',
        );

        McpConfigLoader::resolve([
            "missing" => [
                "command" => '${env:MCP_CONFIG_LOADER_MISSING}',
            ],
        ]);
    }

    private static function setEnvironment(string $name, string $value): void
    {
        putenv($name . "=" . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    private static function unsetEnvironment(string $name): void
    {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }

    private static function readPrivateProperty(
        object $object,
        string $name,
    ): mixed {
        $reflection = new \ReflectionObject($object);
        while (!$reflection->hasProperty($name)) {
            $parent = $reflection->getParentClass();
            self::assertNotFalse(
                $parent,
                sprintf('Property "%s" was not found.', $name),
            );
            $reflection = $parent;
        }

        return $reflection->getProperty($name)->getValue($object);
    }
}
