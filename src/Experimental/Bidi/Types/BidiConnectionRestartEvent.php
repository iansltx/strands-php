<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

use Strands\Experimental\Bidi\Models\BidiModelTimeoutException;

final readonly class BidiConnectionRestartEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_connection_restart';

    public function __construct(public BidiModelTimeoutException $timeoutError)
    {
    }

    /** @return array{type: string, message: string, restart_config: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'message' => $this->timeoutError->getMessage(),
            'restart_config' => $this->timeoutError->restartConfig,
        ];
    }
}
