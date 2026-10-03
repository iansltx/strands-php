<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Agent\Agent;

/**
 * Strategies that need agent registration (eager hooks) implement this
 * optional lifecycle. The context manager calls init() once when the owning
 * agent initializes, before the first pipeline run.
 */
interface AgentAwareStrategy
{
    public function init(Agent $agent, ?Stash $stash): void;
}
