<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpResource implements \JsonSerializable
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public string $uri,
        public string $name,
        public string $description = '',
        public ?string $mimeType = null,
        public array $raw = [],
    ) {
        if ($uri === '') {
            throw new \InvalidArgumentException('MCP resource URI must not be empty.');
        }

        if ($name === '') {
            throw new \InvalidArgumentException('MCP resource name must not be empty.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $uri = $data['uri'] ?? null;
        if (!is_string($uri) || $uri === '') {
            throw new \UnexpectedValueException('MCP resource payload is missing a non-empty uri.');
        }

        $name = $data['name'] ?? $uri;
        if (!is_string($name) || $name === '') {
            $name = $uri;
        }

        $description = $data['description'] ?? '';
        if (!is_string($description)) {
            $description = '';
        }

        $mimeType = $data['mimeType'] ?? null;
        if ($mimeType !== null && !is_string($mimeType)) {
            $mimeType = null;
        }

        return new self($uri, $name, $description, $mimeType, $data);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'uri' => $this->uri,
            'name' => $this->name,
            'description' => $this->description,
        ];

        if ($this->mimeType !== null) {
            $data['mimeType'] = $this->mimeType;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
