<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Bidi\Agent\LocalBidiAgent;
use Strands\Messages\Message;

final class BidiMessageAddedEvent extends BidiHookEvent
{
    public function __construct(LocalBidiAgent $agent, public readonly Message $message)
    {
        parent::__construct($agent);
    }
}
