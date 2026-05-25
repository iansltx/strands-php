<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiTranscriptStreamEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_transcript_stream';

    /** @param array<string, mixed> $delta */
    public function __construct(
        public array $delta,
        public string $text,
        public string $role,
        public bool $isFinal,
        public ?string $currentTranscript = null,
    ) {
        self::assertIn($this->role, ['user', 'assistant'], 'role');
    }

    /** @return array{type: string, delta: array<string, mixed>, text: string, role: string, is_final: bool, current_transcript?: string} */
    public function toArray(): array
    {
        $data = [
            'type' => self::TYPE,
            'delta' => $this->delta,
            'text' => $this->text,
            'role' => $this->role,
            'is_final' => $this->isFinal,
        ];
        if ($this->currentTranscript !== null) {
            $data['current_transcript'] = $this->currentTranscript;
        }

        return $data;
    }
}
