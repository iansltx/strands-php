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
        public ?string $trackingId = null,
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

    /** @return array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>, tracking_id?: string} */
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

        if ($this->trackingId !== null) {
            $data["tracking_id"] = $this->trackingId;
        }

        return $data;
    }

    /** @return array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>, tracking_id?: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>, tracking_id?: string, trackingId?: string, id?: string} $data */
    public static function fromArray(array $data): self
    {
        return self::hydrate($data, null);
    }

    /** @param array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>, tracking_id?: string, trackingId?: string, id?: string} $data */
    public static function fromSavedArray(array $data, bool $warn = true): self
    {
        return self::hydrate($data, $warn);
    }

    /** @param array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>, tracking_id?: string, trackingId?: string, id?: string} $data */
    private static function hydrate(array $data, ?bool $warn): self
    {
        return new self(
            role: Role::from($data["role"]),
            content: array_map(
                $warn === null ? ContentBlockFactory::fromArray(...) : static fn (array $block): ContentBlock =>
                    ContentBlockFactory::fromSavedArray($block, $warn),
                $data["content"],
            ),
            metadata: $data["metadata"] ?? null,
            trackingId: $data["tracking_id"] ?? $data['trackingId'] ?? $data['id'] ?? null,
        );
    }

    /** @param array<string, mixed>|null $metadata */
    public function withMetadata(?array $metadata): self
    {
        return new self(
            $this->role,
            $this->content,
            $metadata,
            $this->trackingId,
        );
    }

    public function text(): string
    {
        $text = "";
        foreach ($this->content as $block) {
            if ($block instanceof TextBlock || $block instanceof SummaryBlock) {
                $text .= $block->text;
            }
            if ($block instanceof CitationsBlock) {
                foreach ($block->content as $item) {
                    $text .= $item["text"];
                }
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
