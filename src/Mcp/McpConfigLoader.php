<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Support\Json;

final class McpConfigLoader
{
    private function __construct()
    {
    }

    /**
     * @param string|array<string, mixed>|object $config
     * @return array<string, McpResolvedServerConfig>
     */
    public static function resolve(
        string|array|object $config,
        ?McpClientConfig $defaults = null,
        bool $continueOnError = false,
        bool $prefixWithServerName = false,
    ): array {
        $normalized = self::normalizeConfig($config);
        $globalContinueOnError = $normalized["continueOnError"] ?? $continueOnError;
        $resolved = [];

        foreach ($normalized["servers"] as $name => $server) {
            if (!is_string($name) || $name === "") {
                throw new \InvalidArgumentException(
                    "MCP server config names must be non-empty strings.",
                );
            }

            if (!is_array($server)) {
                throw new \InvalidArgumentException(
                    sprintf('MCP server "%s" config must be an object.', $name),
                );
            }

            $continueOnError = self::optionalBool(
                $server,
                "continueOnError",
                $globalContinueOnError,
            );

            if (self::optionalBool($server, "disabled", false)) {
                continue;
            }

            try {
                $clientConfig = self::buildClientConfig(
                    $name,
                    $server,
                    $defaults,
                    $continueOnError,
                    $prefixWithServerName,
                );
                $resolved[$name] = new McpResolvedServerConfig(
                    $name,
                    self::buildTransport(
                        $server,
                        $clientConfig->requestTimeoutSeconds,
                        $name,
                    ),
                    $clientConfig,
                    $continueOnError,
                );
            } catch (\Throwable $exception) {
                if (!$continueOnError) {
                    throw $exception;
                }
            }
        }

        return $resolved;
    }

    /**
     * @param string|array<string, mixed>|object $config
     * @return array<string, TransportMcpClient>
     */
    public static function load(
        string|array|object $config,
        ?McpClientConfig $defaults = null,
        bool $continueOnError = false,
        bool $prefixWithServerName = false,
    ): array {
        $clients = [];
        foreach (self::resolve($config, $defaults, $continueOnError, $prefixWithServerName) as $name => $server) {
            $clients[$name] = $server->client();
        }

        return $clients;
    }

    /**
     * @param string|array<string, mixed>|object $config
     * @return array{servers: array<string, mixed>, continueOnError: bool|null}
     */
    private static function normalizeConfig(string|array|object $config): array
    {
        if (is_string($config)) {
            $config = self::readJsonFile($config);
        } else {
            $config = self::normalizeValue($config);
        }

        if (!is_array($config)) {
            throw new \InvalidArgumentException(
                "MCP config must be an object.",
            );
        }

        $globalContinueOnError = array_key_exists("continueOnError", $config)
            ? self::boolValue($config["continueOnError"], "continueOnError")
            : null;
        if (array_key_exists("mcpServers", $config)) {
            $servers = $config["mcpServers"];
        } else {
            $servers = $config;
            unset($servers["continueOnError"]);
        }

        if (
            !is_array($servers) ||
            ($servers !== [] && array_is_list($servers))
        ) {
            throw new \InvalidArgumentException(
                "MCP config must be an object mapping server names to configs.",
            );
        }

        /** @var array<string, mixed> $servers */
        return [
            "servers" => $servers,
            "continueOnError" => $globalContinueOnError,
        ];
    }

    /** @return array<string, mixed> */
    private static function readJsonFile(string $path): array
    {
        if (str_starts_with($path, "~/")) {
            $home = getenv("HOME");
            if ($home === false || $home === "") {
                throw new \RuntimeException(
                    "Unable to expand MCP config path: HOME is not set.",
                );
            }

            $path =
                rtrim($home, DIRECTORY_SEPARATOR) .
                DIRECTORY_SEPARATOR .
                substr($path, 2);
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException(
                sprintf('Unable to read MCP config file "%s".', $path),
            );
        }

        return self::normalizeValue(Json::decodeObject($contents));
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        if (!is_array($value)) {
            return $value;
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = self::normalizeValue($item);
        }

        return $normalized;
    }

    /** @param array<string, mixed> $server */
    private static function buildTransport(
        array $server,
        int $timeoutSeconds,
        string $name,
    ): McpTransport {
        $hasCommand = array_key_exists("command", $server);
        $hasUrl = array_key_exists("url", $server);

        if ($hasCommand && $hasUrl && !array_key_exists("transport", $server)) {
            throw new \InvalidArgumentException(
                'MCP server config has both "command" and "url"; set "transport" explicitly or remove one.',
            );
        }

        $transport = self::optionalString($server, "transport");
        $transport ??= $hasCommand ? "stdio" : ($hasUrl ? "http" : null);

        return match ($transport) {
            "stdio" => self::buildStdioTransport($server, $timeoutSeconds),
            "http",
            "streamable-http",
            "streamable_http"
                => self::buildHttpTransport($server, $timeoutSeconds, $name),
            "sse" => self::buildSseTransport($server, $timeoutSeconds, $name),
            null => throw new \InvalidArgumentException(
                'MCP server config must include either "command" or "url".',
            ),
            default => throw new \InvalidArgumentException(
                sprintf('Unsupported MCP transport type "%s".', $transport),
            ),
        };
    }

    /** @param array<string, mixed> $server */
    private static function buildStdioTransport(
        array $server,
        int $timeoutSeconds,
    ): StdioMcpTransport {
        return new StdioMcpTransport(
            self::requiredInterpolatedString(
                $server,
                "command",
                'Stdio MCP transport requires "command".',
            ),
            self::optionalInterpolatedStringList($server, "args"),
            self::stdioEnvironment($server),
            self::optionalInterpolatedString($server, "cwd"),
            $timeoutSeconds,
        );
    }

    /** @param array<string, mixed> $server */
    private static function buildHttpTransport(
        array $server,
        int $timeoutSeconds,
        string $name,
    ): HttpMcpTransport {
        return new HttpMcpTransport(
            self::requiredInterpolatedString(
                $server,
                "url",
                'HTTP MCP transport requires "url".',
            ),
            headers: self::optionalInterpolatedStringMap($server, "headers"),
            timeoutSeconds: $timeoutSeconds,
            credentials: self::buildCredentials($server, $name),
        );
    }

    /** @param array<string, mixed> $server */
    private static function buildSseTransport(
        array $server,
        int $timeoutSeconds,
        string $name,
    ): SseMcpTransport {
        return new SseMcpTransport(
            self::requiredInterpolatedString(
                $server,
                "url",
                'SSE MCP transport requires "url".',
            ),
            headers: self::optionalInterpolatedStringMap($server, "headers"),
            timeoutSeconds: $timeoutSeconds,
            credentials: self::buildCredentials($server, $name),
        );
    }

    /**
     * Build OAuth client credentials from a server entry's `auth` key.
     *
     * `auth` holds client credentials for the OAuth machine-to-machine
     * (client_credentials grant) and is only supported for HTTP transports.
     *
     * @param array<string, mixed> $server
     */
    private static function buildCredentials(
        array $server,
        string $name,
    ): ?McpOAuthCredentials {
        if (!array_key_exists("auth", $server)) {
            return null;
        }

        if ($server["auth"] === null) {
            return null;
        }

        if (
            !is_array($server["auth"])
            || ($server["auth"] !== [] && array_is_list($server["auth"]))
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    "server '%s': 'auth' must be an object with 'client_id' and 'client_secret'",
                    $name,
                ),
            );
        }

        /** @var array<string, mixed> $auth */
        $auth = [];
        /** @var mixed $value */
        foreach ($server["auth"] as $authKey => $value) {
            $authKey = (string) $authKey;
            $auth[$authKey] = is_string($value) ? self::interpolateEnv($value) : $value;
        }

        return McpOAuthCredentials::fromArray($auth, $name);
    }

    /** @param array<string, mixed> $server */
    private static function buildClientConfig(
        string $name,
        array $server,
        ?McpClientConfig $defaults,
        bool $continueOnError,
        bool $prefixWithServerName,
    ): McpClientConfig {
        $base = $defaults ?? new McpClientConfig(serverName: $name);

        return new McpClientConfig(
            serverName: self::optionalString($server, "serverName") ?? $name,
            toolNamePrefix: self::optionalString(
                $server,
                "toolNamePrefix",
                $base->toolNamePrefix ?? ($prefixWithServerName
                    ? (preg_replace('/[^a-zA-Z0-9_-]/', '_', $name) ?? $name) . '_'
                    : null),
            ),
            requestTimeoutSeconds: self::optionalInt(
                $server,
                "requestTimeoutSeconds",
                self::optionalInt(
                    $server,
                    "timeoutSeconds",
                    $base->requestTimeoutSeconds,
                ),
            ),
            protocolVersion: self::optionalString($server, "protocolVersion") ??
                $base->protocolVersion,
            clientInfo: self::optionalArray(
                $server,
                "clientInfo",
                $base->clientInfo,
            ),
            capabilities: self::optionalArray(
                $server,
                "capabilities",
                $base->capabilities,
            ),
            toolFilter: $base->toolFilter,
            elicitationHandler: $base->elicitationHandler,
            hooks: $base->hooks,
            continueOnError: $continueOnError,
            progressHandler: $base->progressHandler,
            onToolsChanged: $base->onToolsChanged,
            useServerDiscovery: self::optionalBool($server, 'useServerDiscovery', $base->useServerDiscovery),
            inputRequiredMaxRounds: self::optionalInt($server, 'inputRequiredMaxRounds', $base->inputRequiredMaxRounds),
            meta: array_key_exists('meta', $server) ? self::optionalArray($server, 'meta', []) : $base->meta,
            listMaxPages: self::optionalInt($server, 'listMaxPages', $base->listMaxPages),
            taskInputHandler: $base->taskInputHandler,
            resetTimeoutOnProgress: self::optionalBool($server, 'resetTimeoutOnProgress', $base->resetTimeoutOnProgress),
            maxTotalRequestSeconds: isset($server['maxTotalRequestSeconds'])
                ? self::optionalInt($server, 'maxTotalRequestSeconds', 0) : $base->maxTotalRequestSeconds,
            startupTimeoutSeconds: self::optionalInt(
                $server,
                'startupTimeoutSeconds',
                self::optionalInt($server, 'startup_timeout', $base->startupTimeoutSeconds),
            ),
            autoReconnect: self::optionalBool(
                $server,
                'autoReconnect',
                self::optionalBool($server, 'auto_reconnect', $base->autoReconnect),
            ),
            taskExecution: self::taskExecutionConfig(
                $server,
                $base->taskExecution,
            ),
        );
    }

    /** @param array<string, mixed> $server */
    private static function taskExecutionConfig(
        array $server,
        ?McpTaskExecutionConfig $default,
    ): ?McpTaskExecutionConfig {
        $value = $server["tasksConfig"] ?? ($server["taskExecution"] ?? null);
        if ($value === null) {
            return $default;
        }

        if ($value instanceof McpTaskExecutionConfig) {
            return $value;
        }

        $value = self::normalizeValue($value);
        if (!is_array($value)) {
            throw new \InvalidArgumentException(
                "MCP task execution config must be an object.",
            );
        }

        /** @var array<string, mixed> $value */
        $base = $default ?? new McpTaskExecutionConfig();

        return new McpTaskExecutionConfig(
            ttlMilliseconds: self::optionalInt(
                $value,
                "ttlMilliseconds",
                $base->ttlMilliseconds,
            ),
            pollTimeoutSeconds: self::optionalInt(
                $value,
                "pollTimeoutSeconds",
                $base->pollTimeoutSeconds,
            ),
            pollIntervalMilliseconds: self::optionalInt(
                $value,
                "pollIntervalMilliseconds",
                $base->pollIntervalMilliseconds,
            ),
            createMethod: self::optionalString($value, "createMethod") ??
                $base->createMethod,
            getMethod: self::optionalString($value, "getMethod") ??
                $base->getMethod,
            resultMethod: self::optionalString($value, "resultMethod") ??
                $base->resultMethod,
            requestTimeoutMilliseconds: self::optionalInt($value, 'requestTimeoutMilliseconds', $base->requestTimeoutMilliseconds),
        );
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    private static function stdioEnvironment(array $server): array
    {
        if (!array_key_exists("env", $server)) {
            return [];
        }

        return array_replace(
            self::defaultEnvironment(),
            self::optionalInterpolatedStringMap($server, "env"),
        );
    }

    /** @return array<string, string> */
    private static function defaultEnvironment(): array
    {
        $environment = [];
        $values = getenv();
        if (!is_array($values)) {
            return $environment;
        }

        foreach ($values as $name => $value) {
            if ($name !== "" && $value !== "") {
                $environment[$name] = $value;
            }
        }

        return $environment;
    }

    /** @param array<string, mixed> $input */
    private static function requiredInterpolatedString(
        array $input,
        string $key,
        string $message,
    ): string {
        if (!array_key_exists($key, $input)) {
            throw new \InvalidArgumentException($message);
        }

        return self::interpolateEnv(self::stringValue($input[$key], $key));
    }

    /** @param array<string, mixed> $input */
    private static function optionalInterpolatedString(
        array $input,
        string $key,
    ): ?string {
        $value = self::optionalString($input, $key);

        return $value === null ? null : self::interpolateEnv($value);
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private static function optionalInterpolatedStringList(
        array $input,
        string $key,
    ): array {
        if (!array_key_exists($key, $input)) {
            return [];
        }

        $value = $input[$key];
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException(
                sprintf('MCP "%s" must be a list of strings.', $key),
            );
        }

        return array_map(
            static fn(mixed $item): string => self::interpolateEnv(
                self::stringValue($item, $key),
            ),
            $value,
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private static function optionalInterpolatedStringMap(
        array $input,
        string $key,
    ): array {
        if (!array_key_exists($key, $input)) {
            return [];
        }

        $value = self::normalizeValue($input[$key]);
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new \InvalidArgumentException(
                sprintf('MCP "%s" must be an object of strings.', $key),
            );
        }

        $map = [];
        foreach ($value as $name => $item) {
            if (!is_string($name) || $name === "") {
                throw new \InvalidArgumentException(
                    sprintf('MCP "%s" names must be non-empty strings.', $key),
                );
            }

            $map[$name] = self::interpolateEnv(self::stringValue($item, $key));
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $default
     * @return array<string, mixed>
     */
    private static function optionalArray(
        array $input,
        string $key,
        array $default,
    ): array {
        if (!array_key_exists($key, $input)) {
            return $default;
        }

        $value = self::normalizeValue($input[$key]);
        if (!is_array($value)) {
            throw new \InvalidArgumentException(
                sprintf('MCP "%s" must be an object.', $key),
            );
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @param array<string, mixed> $input */
    private static function optionalString(
        array $input,
        string $key,
        ?string $default = null,
    ): ?string {
        if (!array_key_exists($key, $input)) {
            return $default;
        }

        return self::stringValue($input[$key], $key);
    }

    /** @param array<string, mixed> $input */
    private static function optionalInt(
        array $input,
        string $key,
        int $default,
    ): int {
        if (!array_key_exists($key, $input)) {
            return $default;
        }

        $value = $input[$key];
        if (!is_int($value)) {
            throw new \InvalidArgumentException(
                sprintf('MCP "%s" must be an integer.', $key),
            );
        }

        return $value;
    }

    /** @param array<string, mixed> $input */
    private static function optionalBool(
        array $input,
        string $key,
        bool $default,
    ): bool {
        if (!array_key_exists($key, $input)) {
            return $default;
        }

        return self::boolValue($input[$key], $key);
    }

    private static function stringValue(mixed $value, string $key): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException(
                sprintf('MCP "%s" must be a string.', $key),
            );
        }

        return $value;
    }

    private static function boolValue(mixed $value, string $key): bool
    {
        if (!is_bool($value)) {
            throw new \InvalidArgumentException(
                sprintf('MCP "%s" must be a boolean.', $key),
            );
        }

        return $value;
    }

    private static function interpolateEnv(string $value): string
    {
        return preg_replace_callback(
            '/\$\{(?:env:)?([^}]+)\}/',
            static function (array $matches): string {
                $name = $matches[1];
                $resolved = getenv($name);
                if (
                    $resolved === false &&
                    array_key_exists($name, $_ENV) &&
                    is_string($_ENV[$name])
                ) {
                    $resolved = $_ENV[$name];
                }

                if (
                    $resolved === false &&
                    array_key_exists($name, $_SERVER) &&
                    is_string($_SERVER[$name])
                ) {
                    $resolved = $_SERVER[$name];
                }

                if ($resolved === false) {
                    throw new \RuntimeException(
                        sprintf('Environment variable "%s" is not set.', $name),
                    );
                }

                return $resolved;
            },
            $value,
        ) ?? $value;
    }
}
