<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpResourceTemplate implements \JsonSerializable
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public string $uriTemplate,
        public string $name,
        public string $description = '',
        public ?string $mimeType = null,
        public array $raw = [],
    ) {
        if ($uriTemplate === '') {
            throw new \InvalidArgumentException('MCP resource template URI template must not be empty.');
        }

        if ($name === '') {
            throw new \InvalidArgumentException('MCP resource template name must not be empty.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $uriTemplate = $data['uriTemplate'] ?? null;
        if (!is_string($uriTemplate) || $uriTemplate === '') {
            throw new \UnexpectedValueException('MCP resource template payload is missing a non-empty uriTemplate.');
        }

        $name = $data['name'] ?? $uriTemplate;
        if (!is_string($name) || $name === '') {
            $name = $uriTemplate;
        }

        $description = $data['description'] ?? '';
        if (!is_string($description)) {
            $description = '';
        }

        $mimeType = $data['mimeType'] ?? null;
        if ($mimeType !== null && !is_string($mimeType)) {
            $mimeType = null;
        }

        return new self($uriTemplate, $name, $description, $mimeType, $data);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'uriTemplate' => $this->uriTemplate,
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
