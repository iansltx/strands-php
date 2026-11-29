<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Bidi\Agent\LocalBidiAgent;

abstract class BidiHookEvent
{
    public function __construct(public readonly LocalBidiAgent $agent)
    {
    }

    public function shouldReverseCallbacks(): bool
    {
        return false;
    }
}
