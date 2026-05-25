<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Models\BidiModelTimeoutException;

final class BidiBeforeConnectionRestartEvent extends BidiHookEvent
{
    public function __construct(BidiAgent $agent, public readonly BidiModelTimeoutException $timeoutError)
    {
        parent::__construct($agent);
    }
}
