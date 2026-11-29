<?php

declare(strict_types=1);

namespace Strands\Messages;

use Strands\Support\Json;

final readonly class SummaryBlock implements ContentBlock
{
    public function __construct(
        public string $text,
        public ?string $provider = null,
        public ?string $signature = null,
    ) {
    }

    public function type(): string
    {
        return 'summaryBlock';
    }

    /** @return array{summary: array<string, mixed>} */
    public function toArray(): array
    {
        return ['summary' => Json::omitNull([
            'text' => $this->text,
            'provider' => $this->provider,
            'signature' => $this->signature,
        ])];
    }

    /** @return array{summary: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
