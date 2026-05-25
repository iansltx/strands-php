<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class TextBlock implements ContentBlock
{
    public function __construct(public string $text)
    {
    }

    public function type(): string
    {
        return 'textBlock';
    }

    /** @return array{text: string} */
    public function toArray(): array
    {
        return ['text' => $this->text];
    }

    /** @return array{text: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{text: string} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['text']);
    }
}
