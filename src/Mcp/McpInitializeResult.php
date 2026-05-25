<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpInitializeResult implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $capabilities
     * @param array<string, mixed> $serverInfo
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $protocolVersion,
        public array $capabilities = [],
        public array $serverInfo = [],
        public ?string $instructions = null,
        public array $raw = [],
    ) {
        if ($protocolVersion === '') {
            throw new \InvalidArgumentException('MCP protocol version must not be empty.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $protocolVersion = $data['protocolVersion'] ?? '2025-11-25';
        if (!is_string($protocolVersion) || $protocolVersion === '') {
            throw new \UnexpectedValueException('MCP initialize result protocolVersion must be a non-empty string.');
        }

        $capabilities = $data['capabilities'] ?? [];
        if (!is_array($capabilities)) {
            throw new \UnexpectedValueException('MCP initialize result capabilities must be an object.');
        }

        $serverInfo = $data['serverInfo'] ?? [];
        if (!is_array($serverInfo)) {
            throw new \UnexpectedValueException('MCP initialize result serverInfo must be an object.');
        }

        $instructions = $data['instructions'] ?? null;
        if ($instructions !== null && !is_string($instructions)) {
            $instructions = null;
        }

        /** @var array<string, mixed> $capabilities */
        /** @var array<string, mixed> $serverInfo */
        return new self(
            $protocolVersion,
            $capabilities,
            $serverInfo,
            $instructions,
            $data,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'protocolVersion' => $this->protocolVersion,
            'capabilities' => $this->capabilities,
            'serverInfo' => $this->serverInfo,
        ];

        if ($this->instructions !== null) {
            $data['instructions'] = $this->instructions;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
