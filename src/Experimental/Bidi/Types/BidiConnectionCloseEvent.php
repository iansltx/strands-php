<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiConnectionCloseEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_connection_close';

    public function __construct(public string $connectionId, public string $reason)
    {
        self::assertIn($this->reason, ['client_disconnect', 'timeout', 'error', 'complete', 'user_request'], 'reason');
    }

    /** @return array{type: string, connection_id: string, reason: string} */
    public function toArray(): array
    {
        return ['type' => self::TYPE, 'connection_id' => $this->connectionId, 'reason' => $this->reason];
    }
}
