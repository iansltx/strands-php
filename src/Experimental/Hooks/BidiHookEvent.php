<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Experimental\Bidi\Agent\BidiAgent;

abstract class BidiHookEvent
{
    public function __construct(public readonly BidiAgent $agent)
    {
    }

    public function shouldReverseCallbacks(): bool
    {
        return false;
    }
}
