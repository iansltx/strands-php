<?php

declare(strict_types=1);

namespace Strands\Bidi\Hooks;

use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Types\BidiConnectionRestartEvent;

final readonly class BidiAfterConnectionRestartEvent
{
    public function __construct(public BidiAgent $agent, public BidiConnectionRestartEvent $restart, public ?\Throwable $error = null)
    {
    }
}
