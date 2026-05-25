<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Experimental\Bidi\Agent\BidiAgent;

final class BidiAfterConnectionRestartEvent extends BidiHookEvent
{
    public function __construct(BidiAgent $agent, public readonly ?\Throwable $exception = null)
    {
        parent::__construct($agent);
    }
}
