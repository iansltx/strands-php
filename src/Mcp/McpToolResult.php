<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;

final readonly class McpToolResult implements \JsonSerializable
{
    /**
     * @param list<ContentBlock> $content
     * @param array<string, mixed>|null $structuredContent
     * @param array<string, mixed>|null $metadata
     */
    public function __construct(
        public array $content = [],
        public bool $isError = false,
        public ?array $structuredContent = null,
        public ?array $metadata = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $items = $data["content"] ?? [];
        if (!is_array($items)) {
            throw new \UnexpectedValueException(
                "MCP tool result content must be an array.",
            );
        }

        $content = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new \UnexpectedValueException(
                    "MCP tool result content items must be arrays.",
                );
            }

            /** @var array<string, mixed> $item */
            $content[] = self::contentBlockFromArray($item);
        }

        $isError = $data["isError"] ?? false;
        if (!is_bool($isError)) {
            $isError = false;
        }

        $structuredContent = $data["structuredContent"] ?? null;
        if ($structuredContent !== null && !is_array($structuredContent)) {
            $structuredContent = null;
        }

        $metadata = $data["_meta"] ?? ($data["metadata"] ?? null);
        if ($metadata !== null && !is_array($metadata)) {
            $metadata = null;
        }

        /** @var array<string, mixed>|null $structuredContent */
        /** @var array<string, mixed>|null $metadata */
        return new self($content, $isError, $structuredContent, $metadata);
    }

    public static function text(string $text, bool $isError = false): self
    {
        return new self([new TextBlock($text)], $isError);
    }

    /** @param array<string, mixed> $json */
    public static function json(array $json, bool $isError = false): self
    {
        return new self([new JsonBlock($json)], $isError);
    }

    public function toToolResultBlock(string $toolUseId): ToolResultBlock
    {
        $content = $this->content;
        if ($content === []) {
            $content = [new TextBlock("")];
        }

        return new ToolResultBlock(
            toolUseId: $toolUseId,
            status: $this->isError ? "error" : "success",
            content: $content,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            "content" => array_map(
                static fn(ContentBlock $block): array => $block->toArray(),
                $this->content,
            ),
            "isError" => $this->isError,
        ];

        if ($this->structuredContent !== null) {
            $data["structuredContent"] = $this->structuredContent;
        }

        if ($this->metadata !== null) {
            $data["metadata"] = $this->metadata;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $item */
    private static function contentBlockFromArray(array $item): ContentBlock
    {
        $type = $item["type"] ?? null;

        if ($type === "text") {
            $text = $item["text"] ?? "";

            return new TextBlock(is_scalar($text) ? (string) $text : "");
        }

        if ($type === "json") {
            return new JsonBlock($item["json"] ?? null);
        }

        if (
            $type === "resource" &&
            isset($item["resource"]) &&
            is_array($item["resource"])
        ) {
            /** @var array<string, mixed> $resource */
            $resource = $item["resource"];
            $text = $resource["text"] ?? null;
            if (is_string($text)) {
                return new TextBlock($text);
            }

            $blob = $resource["blob"] ?? null;
            $mimeType = $resource["mimeType"] ?? null;
            if (
                is_string($blob) &&
                is_string($mimeType) &&
                self::isTextualMimeType($mimeType)
            ) {
                $decoded = base64_decode($blob, true);

                return new TextBlock($decoded === false ? "" : $decoded);
            }
        }

        return new JsonBlock($item);
    }

    private static function isTextualMimeType(string $mimeType): bool
    {
        return str_starts_with($mimeType, "text/") ||
            in_array(
                $mimeType,
                [
                    "application/json",
                    "application/xml",
                    "application/javascript",
                    "application/yaml",
                    "application/x-yaml",
                ],
                true,
            ) ||
            str_ends_with($mimeType, "+json") ||
            str_ends_with($mimeType, "+xml");
    }
}
