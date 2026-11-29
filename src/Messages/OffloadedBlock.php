<?php

declare(strict_types=1);

namespace Strands\Messages;

use Strands\Support\Json;

/** A text placeholder carrying the archive reference and size of the content it replaces. */
final readonly class OffloadedBlock extends TextBlock
{
    /** @param 'drop'|'truncate'|'summarize' $method */
    public function __construct(
        string $text,
        public string $method,
        public ?string $ref = null,
        public ?int $tokens = null,
    ) {
        if (!in_array($method, ['drop', 'truncate', 'summarize'], true)) {
            throw new \InvalidArgumentException('Unknown offload method ' . $method);
        }
        if ($tokens !== null && $tokens < 0) {
            throw new \InvalidArgumentException('Offloaded token count must be nonnegative.');
        }
        parent::__construct($text);
    }

    /** @return array{text: string, offloaded: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'offloaded' => Json::omitNull(['method' => $this->method, 'ref' => $this->ref, 'tokens' => $this->tokens]),
        ];
    }
}
