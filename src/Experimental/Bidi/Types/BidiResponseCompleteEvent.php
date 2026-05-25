<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiResponseCompleteEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_response_complete';

    public function __construct(public string $responseId, public string $stopReason)
    {
        self::assertIn($this->stopReason, ['complete', 'error', 'interrupted', 'tool_use'], 'stop_reason');
    }

    /** @return array{type: string, response_id: string, stop_reason: string} */
    public function toArray(): array
    {
        return ['type' => self::TYPE, 'response_id' => $this->responseId, 'stop_reason' => $this->stopReason];
    }
}
