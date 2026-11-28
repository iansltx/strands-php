<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class InjectedBlock implements ContentBlock
{
    public function __construct(public string $text, public string $source)
    {
    }

    public function type(): string
    {
        return 'injectedBlock';
    }

    /** @return array{injected: array{text: string, source: string}} */
    public function toArray(): array
    {
        return ['injected' => ['text' => $this->text, 'source' => $this->source]];
    }

    /** @return array{injected: array{text: string, source: string}} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
