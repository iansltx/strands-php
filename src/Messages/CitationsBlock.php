<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class CitationsBlock implements ContentBlock
{
    /**
     * @param list<array<string, mixed>> $citations
     * @param list<array{text: string}> $content
     */
    public function __construct(
        public array $citations,
        public array $content,
    ) {
    }

    public function type(): string
    {
        return "citationsBlock";
    }

    /** @return array{citationsContent: array{citations: list<array<string, mixed>>, content: list<array{text: string}>}} */
    public function toArray(): array
    {
        return [
            "citationsContent" => [
                "citations" => $this->citations,
                "content" => $this->content,
            ],
        ];
    }

    /** @return array{citations: array{citations: list<array<string, mixed>>, content: list<array{text: string}>}} */
    public function toLegacyArray(): array
    {
        return [
            "citations" => [
                "citations" => $this->citations,
                "content" => $this->content,
            ],
        ];
    }

    /** @return array{citationsContent: array{citations: list<array<string, mixed>>, content: list<array{text: string}>}} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, array<string, mixed>> $data */
    public static function fromArray(array $data): self
    {
        $citations =
            isset($data["citationsContent"]) &&
            is_array($data["citationsContent"])
                ? $data["citationsContent"]
                : $data["citations"];

        return new self(
            $citations["citations"] ?? [],
            $citations["content"] ?? [],
        );
    }
}
