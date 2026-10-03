<?php

declare(strict_types=1);

namespace Strands\Tools;

final readonly class ToolSpec implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed>|null $outputSchema
     * @param array<string, mixed>|null $annotations
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema = ["type" => "object"],
        public ?array $outputSchema = null,
        public ?array $annotations = null,
    ) {
        ToolName::assertValid($name);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            "name" => $this->name,
            "description" => $this->description,
            "inputSchema" => $this->inputSchema,
        ];
        if ($this->outputSchema !== null) {
            $data["outputSchema"] = $this->outputSchema;
        }
        if ($this->annotations !== null && $this->annotations !== []) {
            $data["annotations"] = $this->annotations;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function normalized(): array
    {
        return SchemaValidator::normalizeToolSpec($this);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
