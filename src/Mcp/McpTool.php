<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpTool implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed> $execution
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $name,
        public string $description = "",
        public array $inputSchema = ["type" => "object"],
        public array $execution = [],
        public array $raw = [],
    ) {
        if ($name === "") {
            throw new \InvalidArgumentException(
                "MCP tool name must not be empty.",
            );
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $name = $data["name"] ?? null;
        if (!is_string($name) || $name === "") {
            throw new \UnexpectedValueException(
                "MCP tool payload is missing a non-empty name.",
            );
        }

        $description = $data["description"] ?? "";
        if (!is_string($description)) {
            $description = "";
        }

        $inputSchema = $data["inputSchema"] ?? ["type" => "object"];
        if (!is_array($inputSchema)) {
            $inputSchema = ["type" => "object"];
        }

        $execution = $data["execution"] ?? [];
        if (!is_array($execution)) {
            $execution = [];
        }

        /** @var array<string, mixed> $inputSchema */
        /** @var array<string, mixed> $execution */
        return new self($name, $description, $inputSchema, $execution, $data);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            "name" => $this->name,
            "description" => $this->description,
            "inputSchema" => $this->inputSchema,
        ];

        if ($this->execution !== []) {
            $data["execution"] = $this->execution;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
