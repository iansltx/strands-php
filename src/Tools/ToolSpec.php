<?php

declare(strict_types=1);

namespace Strands\Tools;

final readonly class ToolSpec implements \JsonSerializable
{
    /** @param array<string, mixed> $inputSchema */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema = ["type" => "object"],
    ) {
        ToolName::assertValid($name);
    }

    /** @return array{name: string, description: string, inputSchema: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            "name" => $this->name,
            "description" => $this->description,
            "inputSchema" => $this->inputSchema,
        ];
    }

    /** @return array<string, mixed> */
    public function normalized(): array
    {
        return SchemaValidator::normalizeToolSpec($this);
    }

    /** @return array{name: string, description: string, inputSchema: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
