<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;

final class AgentInitializedEvent extends HookEvent
{
    public function __construct(public Agent $agent)
    {
    }
}
