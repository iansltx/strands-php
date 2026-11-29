<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class ToolResultBlock implements ContentBlock
{
    /** @param list<ContentBlock> $content */
    public function __construct(
        public string $toolUseId,
        public string $status,
        public array $content,
        public ?\Throwable $error = null,
    ) {
        if (!in_array($status, ['success', 'error'], true)) {
            throw new \InvalidArgumentException('Tool result status must be success or error.');
        }
    }

    public function type(): string
    {
        return 'toolResultBlock';
    }

    /** @return array{toolResult: array{toolUseId: string, status: string, content: list<array<string, mixed>>}} */
    public function toArray(): array
    {
        return [
            'toolResult' => [
                'toolUseId' => $this->toolUseId,
                'status' => $this->status,
                'content' => array_map(
                    static fn (ContentBlock $block): array => $block->toArray(),
                    $this->content,
                ),
            ],
        ];
    }

    /** @return array{toolResult: array{toolUseId: string, status: string, content: list<array<string, mixed>>}} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{toolResult: array<string, mixed>} $data */
    public static function fromArray(array $data): self
    {
        return self::hydrate($data, null);
    }

    /** @param array{toolResult: array<string, mixed>} $data */
    public static function fromSavedArray(array $data, bool $warn = true): self
    {
        return self::hydrate($data, $warn);
    }

    /** @param array{toolResult: array<string, mixed>} $data */
    private static function hydrate(array $data, ?bool $warn): self
    {
        $toolResult = $data['toolResult'];
        $content = [];
        foreach (($toolResult['content'] ?? []) as $blockData) {
            if (is_array($blockData)) {
                /** @var array<string, mixed> $blockData */
                $content[] = $warn === null ? ContentBlockFactory::fromArray($blockData)
                    : ContentBlockFactory::fromSavedArray($blockData, $warn);
            }
        }

        return new self(
            toolUseId: (string) $toolResult['toolUseId'],
            status: (string) $toolResult['status'],
            content: $content,
        );
    }
}
