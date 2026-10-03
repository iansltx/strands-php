<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpTool implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed> $execution
     * @param array<string, mixed>|null $outputSchema
     * @param array<string, mixed>|null $annotations
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $name,
        public string $description = "",
        public array $inputSchema = ["type" => "object"],
        public array $execution = [],
        public array $raw = [],
        public ?array $outputSchema = null,
        public ?array $annotations = null,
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
        $outputSchema = $data["outputSchema"] ?? null;
        $annotations = $data["annotations"] ?? null;
        /** @var array<string, mixed>|null $outputSchema */
        $outputSchema = is_array($outputSchema) ? $outputSchema : null;
        /** @var array<string, mixed>|null $annotations */
        $annotations = is_array($annotations) ? $annotations : null;

        return new self(
            $name,
            $description,
            $inputSchema,
            $execution,
            $data,
            $outputSchema,
            $annotations,
        );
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

        if ($this->outputSchema !== null) {
            $data["outputSchema"] = $this->outputSchema;
        }
        if ($this->annotations !== null && $this->annotations !== []) {
            $data["annotations"] = $this->annotations;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
