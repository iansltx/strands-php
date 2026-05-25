<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpReadResourceResult implements \JsonSerializable
{
    /**
     * @param list<McpResourceContent> $contents
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public array $contents,
        public array $raw = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $contentsData = $data['contents'] ?? [];
        if (!is_array($contentsData)) {
            throw new \UnexpectedValueException('MCP resources/read response must include a contents array.');
        }

        $contents = [];
        foreach ($contentsData as $content) {
            if (!is_array($content)) {
                throw new \UnexpectedValueException('MCP resource contents must be arrays.');
            }

            /** @var array<string, mixed> $content */
            $contents[] = McpResourceContent::fromArray($content);
        }

        return new self($contents, $data);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'contents' => array_map(
                static fn(McpResourceContent $content): array => $content->toArray(),
                $this->contents,
            ),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
