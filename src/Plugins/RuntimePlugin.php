<?php

declare(strict_types=1);

namespace Strands\Plugins;

use Strands\Agent\Agent;

interface RuntimePlugin
{
    public function initialize(Agent $agent): void;
}
