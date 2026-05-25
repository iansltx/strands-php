<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class ModalityUsage implements \JsonSerializable
{
    public function __construct(
        public string $modality,
        public int $inputTokens,
        public int $outputTokens,
    ) {
        if (!in_array($this->modality, ['text', 'audio', 'image', 'cached'], true)) {
            throw new \InvalidArgumentException('Modality must be text, audio, image, or cached.');
        }
    }

    /** @return array{modality: string, input_tokens: int, output_tokens: int} */
    public function toArray(): array
    {
        return [
            'modality' => $this->modality,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
        ];
    }

    /** @return array{modality: string, input_tokens: int, output_tokens: int} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            modality: (string) ($data['modality'] ?? ''),
            inputTokens: (int) ($data['input_tokens'] ?? 0),
            outputTokens: (int) ($data['output_tokens'] ?? 0),
        );
    }
}
