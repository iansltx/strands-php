<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiInterruptionEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_interruption';

    public function __construct(public string $reason, public ?string $interruptedResponseId = null)
    {
        self::assertIn($this->reason, ['user_speech', 'error'], 'reason');
    }

    /** @return array{type: string, reason: string, interrupted_response_id?: string} */
    public function toArray(): array
    {
        $data = ['type' => self::TYPE, 'reason' => $this->reason];
        if ($this->interruptedResponseId !== null) {
            $data['interrupted_response_id'] = $this->interruptedResponseId;
        }

        return $data;
    }
}
