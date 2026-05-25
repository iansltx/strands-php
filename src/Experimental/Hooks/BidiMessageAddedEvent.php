<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Messages\Message;

final class BidiMessageAddedEvent extends BidiHookEvent
{
    public function __construct(BidiAgent $agent, public readonly Message $message)
    {
        parent::__construct($agent);
    }
}
