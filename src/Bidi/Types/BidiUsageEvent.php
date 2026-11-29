<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

use Strands\Models\Usage;

final readonly class BidiUsageEvent extends BidiEvent
{
    public const string TYPE = 'bidi_usage';

    public function __construct(
        public int $inputTokens,
        public int $outputTokens,
        public int $totalTokens,
        public ?TokenDetails $inputTokenDetails = null,
        public ?TokenDetails $outputTokenDetails = null,
    ) {
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function normalizedUsage(): Usage
    {
        return new Usage(
            inputTokens: $this->inputTokens,
            outputTokens: $this->outputTokens,
            cacheReadInputTokens: $this->inputTokenDetails?->cacheRead,
            providerTotalTokens: $this->totalTokens,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'type' => self::TYPE,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens,
        ];
        if ($this->inputTokenDetails !== null) {
            $data['input_token_details'] = $this->inputTokenDetails->toArray();
        }
        if ($this->outputTokenDetails !== null) {
            $data['output_token_details'] = $this->outputTokenDetails->toArray();
        }
        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        return new self(
            Wire::int($data, 'input_tokens'),
            Wire::int($data, 'output_tokens'),
            Wire::int($data, 'total_tokens'),
            isset($data['input_token_details'])
                ? TokenDetails::fromArray(Wire::map($data, 'input_token_details')) : null,
            isset($data['output_token_details'])
                ? TokenDetails::fromArray(Wire::map($data, 'output_token_details')) : null,
        );
    }
}
