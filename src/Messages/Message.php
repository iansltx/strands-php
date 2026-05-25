<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class Message implements \JsonSerializable
{
    /**
     * @param list<ContentBlock> $content
     * @param array<string, mixed>|null $metadata
     */
    public function __construct(
        public Role $role,
        public array $content,
        public ?array $metadata = null,
    ) {
    }

    /** @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input */
    public static function user(string|ContentBlock|array $input): self
    {
        return new self(Role::User, self::contentFromInput($input));
    }

    /** @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input */
    public static function assistant(string|ContentBlock|array $input): self
    {
        return new self(Role::Assistant, self::contentFromInput($input));
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @return list<ContentBlock>
     */
    private static function contentFromInput(
        string|ContentBlock|array $input,
    ): array {
        if (is_string($input)) {
            return [new TextBlock($input)];
        }

        if ($input instanceof ContentBlock) {
            return [$input];
        }

        $content = [];
        foreach ($input as $item) {
            if ($item instanceof ContentBlock) {
                $content[] = $item;
            } elseif (is_array($item)) {
                /** @var array<string, mixed> $item */
                $content[] = ContentBlockFactory::fromArray($item);
            } else {
                throw new \InvalidArgumentException(
                    "Message content arrays may only contain ContentBlock or array values.",
                );
            }
        }

        return $content;
    }

    /** @return array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} */
    public function toArray(): array
    {
        $data = [
            "role" => $this->role->value,
            "content" => array_map(
                static fn(ContentBlock $block): array => $block->toArray(),
                $this->content,
            ),
        ];

        if ($this->metadata !== null) {
            $data["metadata"] = $this->metadata;
        }

        return $data;
    }

    /** @return array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} $data */
    public static function fromArray(array $data): self
    {
        return new self(
            role: Role::from($data["role"]),
            content: array_map(
                static fn(
                    array $block,
                ): ContentBlock => ContentBlockFactory::fromArray($block),
                $data["content"],
            ),
            metadata: $data["metadata"] ?? null,
        );
    }

    public function text(): string
    {
        $text = "";
        foreach ($this->content as $block) {
            if ($block instanceof TextBlock) {
                $text .= $block->text;
            }
        }

        return $text;
    }

    /** @return list<ToolUseBlock> */
    public function toolUses(): array
    {
        $toolUses = [];
        foreach ($this->content as $block) {
            if ($block instanceof ToolUseBlock) {
                $toolUses[] = $block;
            }
        }

        return $toolUses;
    }
}
