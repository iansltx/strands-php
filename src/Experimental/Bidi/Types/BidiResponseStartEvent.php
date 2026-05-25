<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiResponseStartEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_response_start';

    public function __construct(public string $responseId)
    {
    }

    /** @return array{type: string, response_id: string} */
    public function toArray(): array
    {
        return ['type' => self::TYPE, 'response_id' => $this->responseId];
    }
}
