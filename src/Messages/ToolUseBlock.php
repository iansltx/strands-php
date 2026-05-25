<?php

declare(strict_types=1);

namespace Strands\Messages;

use Strands\Support\Json;

final readonly class ToolUseBlock implements ContentBlock
{
    public function __construct(
        public string $name,
        public string $toolUseId,
        public mixed $input = [],
        public ?string $reasoningSignature = null,
    ) {
    }

    public function type(): string
    {
        return 'toolUseBlock';
    }

    /** @return array{toolUse: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'toolUse' => Json::omitNull([
                'name' => $this->name,
                'toolUseId' => $this->toolUseId,
                'input' => $this->input,
                'reasoningSignature' => $this->reasoningSignature,
            ]),
        ];
    }

    /** @return array{toolUse: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{toolUse: array<string, mixed>} $data */
    public static function fromArray(array $data): self
    {
        $toolUse = $data['toolUse'];

        return new self(
            name: (string) $toolUse['name'],
            toolUseId: (string) $toolUse['toolUseId'],
            input: $toolUse['input'] ?? [],
            reasoningSignature: isset($toolUse['reasoningSignature']) ? (string) $toolUse['reasoningSignature'] : null,
        );
    }
}
