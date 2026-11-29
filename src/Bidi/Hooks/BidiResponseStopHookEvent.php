<?php

declare(strict_types=1);

namespace Strands\Bidi\Hooks;

use Strands\Bidi\Agent\BidiAgent;

final readonly class BidiResponseStopHookEvent
{
    public function __construct(public BidiAgent $agent, public string $responseId)
    {
    }
}
