<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiUsageEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_usage';

    /** @param list<ModalityUsage> $modalityDetails */
    public function __construct(
        public int $inputTokens,
        public int $outputTokens,
        public int $totalTokens,
        public array $modalityDetails = [],
        public ?int $cacheReadInputTokens = null,
        public ?int $cacheWriteInputTokens = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'type' => self::TYPE,
            'inputTokens' => $this->inputTokens,
            'outputTokens' => $this->outputTokens,
            'totalTokens' => $this->totalTokens,
        ];
        if ($this->modalityDetails !== []) {
            $data['modality_details'] = array_map(
                static fn(ModalityUsage $usage): array => $usage->toArray(),
                $this->modalityDetails,
            );
        }
        if ($this->cacheReadInputTokens !== null) {
            $data['cacheReadInputTokens'] = $this->cacheReadInputTokens;
        }
        if ($this->cacheWriteInputTokens !== null) {
            $data['cacheWriteInputTokens'] = $this->cacheWriteInputTokens;
        }

        return $data;
    }
}
