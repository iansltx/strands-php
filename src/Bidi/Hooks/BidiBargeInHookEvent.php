<?php

declare(strict_types=1);

namespace Strands\Bidi\Hooks;

use Strands\Bidi\Agent\BidiAgent;

final readonly class BidiBargeInHookEvent
{
    public function __construct(public BidiAgent $agent)
    {
    }
}
