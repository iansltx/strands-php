<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpResourceContent implements \JsonSerializable
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public string $uri,
        public ?string $mimeType = null,
        public ?string $text = null,
        public ?string $blob = null,
        public array $raw = [],
    ) {
        if ($uri === '') {
            throw new \InvalidArgumentException('MCP resource content URI must not be empty.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $uri = $data['uri'] ?? null;
        if (!is_string($uri) || $uri === '') {
            throw new \UnexpectedValueException('MCP resource content payload is missing a non-empty uri.');
        }

        $mimeType = $data['mimeType'] ?? null;
        if ($mimeType !== null && !is_string($mimeType)) {
            $mimeType = null;
        }

        $text = $data['text'] ?? null;
        if ($text !== null && !is_string($text)) {
            $text = null;
        }

        $blob = $data['blob'] ?? null;
        if ($blob !== null && !is_string($blob)) {
            $blob = null;
        }

        return new self($uri, $mimeType, $text, $blob, $data);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['uri' => $this->uri];
        if ($this->mimeType !== null) {
            $data['mimeType'] = $this->mimeType;
        }
        if ($this->text !== null) {
            $data['text'] = $this->text;
        }
        if ($this->blob !== null) {
            $data['blob'] = $this->blob;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
