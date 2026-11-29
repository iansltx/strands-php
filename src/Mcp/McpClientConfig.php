<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Hooks\HookRegistry;
use Strands\Tools\ToolName;

final readonly class McpClientConfig
{
    public const string MODERN_PROTOCOL_VERSION = '2026-07-28';

    /**
     * The shared default for SEP-2322 multi round-trip input-required retries,
     * matching the official SDKs.
     */
    public const DEFAULT_INPUT_REQUIRED_MAX_ROUNDS = 10;

    /**
     * @param array<string, mixed> $clientInfo
     * @param array<string, mixed> $capabilities
     * @param array<string, mixed>|null $meta
     */
    public function __construct(
        public string $serverName = "mcp",
        public ?string $toolNamePrefix = null,
        public int $requestTimeoutSeconds = 30,
        public string $protocolVersion = "2025-11-25",
        public array $clientInfo = [
            "name" => "strands-php",
            "version" => "0.1.0",
        ],
        public array $capabilities = [],
        public ?McpToolFilter $toolFilter = null,
        public ?McpElicitationHandler $elicitationHandler = null,
        public ?HookRegistry $hooks = null,
        public ?McpTaskExecutionConfig $taskExecution = null,
        public bool $continueOnError = false,
        public ?McpProgressHandler $progressHandler = null,
        public ?McpToolsChangedHandler $onToolsChanged = null,
        public bool $useServerDiscovery = true,
        public int $inputRequiredMaxRounds = self::DEFAULT_INPUT_REQUIRED_MAX_ROUNDS,
        public ?array $meta = null,
        public int $listMaxPages = 64,
        public ?McpTaskInputHandler $taskInputHandler = null,
        public bool $resetTimeoutOnProgress = false,
        public ?int $maxTotalRequestSeconds = null,
        public int $startupTimeoutSeconds = 30,
        public bool $autoReconnect = false,
    ) {
        if ($serverName === "") {
            throw new \InvalidArgumentException(
                "MCP server name must not be empty.",
            );
        }

        if ($requestTimeoutSeconds < 1) {
            throw new \InvalidArgumentException(
                "MCP request timeout must be at least one second.",
            );
        }
        if ($maxTotalRequestSeconds !== null && $maxTotalRequestSeconds < 1) {
            throw new \InvalidArgumentException('MCP total request timeout must be at least one second.');
        }
        if ($startupTimeoutSeconds < 1) {
            throw new \InvalidArgumentException('MCP startup timeout must be at least one second.');
        }

        if ($protocolVersion === "") {
            throw new \InvalidArgumentException(
                "MCP protocol version must not be empty.",
            );
        }

        if ($listMaxPages < 0) {
            throw new \InvalidArgumentException("MCP list page cap must not be negative; zero disables the cap.");
        }

        if ($inputRequiredMaxRounds < 1) {
            throw new \InvalidArgumentException(
                "MCP input-required round cap must be at least one round.",
            );
        }

        if (
            $toolNamePrefix !== null &&
            $toolNamePrefix !== "" &&
            preg_match('/^[a-zA-Z0-9_-]+$/', $toolNamePrefix) !== 1
        ) {
            throw new \InvalidArgumentException(
                "MCP tool name prefix may contain only letters, digits, underscores, or hyphens.",
            );
        }

        $name = $clientInfo["name"] ?? null;
        $version = $clientInfo["version"] ?? null;
        if (
            !is_string($name) ||
            $name === "" ||
            !is_string($version) ||
            $version === ""
        ) {
            throw new \InvalidArgumentException(
                "MCP clientInfo must include non-empty string name and version fields.",
            );
        }
    }

    /** @return array{protocolVersion: string, capabilities: array<string, mixed>, clientInfo: array<string, mixed>} */
    public function initializeParams(): array
    {
        $capabilities = $this->capabilities;
        if (
            $this->elicitationHandler !== null &&
            !array_key_exists("elicitation", $capabilities)
        ) {
            $capabilities["elicitation"] = ['form' => new \stdClass(), 'url' => new \stdClass()];
        }

        return [
            "protocolVersion" => $this->protocolVersion,
            "capabilities" => $capabilities,
            "clientInfo" => $this->clientInfo,
        ];
    }

    public function localToolName(string $remoteName): string
    {
        $localName = ($this->toolNamePrefix ?? "") . $remoteName;
        ToolName::assertValid($localName);

        return $localName;
    }
}
