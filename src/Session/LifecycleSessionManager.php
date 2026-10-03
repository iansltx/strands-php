<?php

declare(strict_types=1);

namespace Strands\Session;

use Strands\Agent\Agent;
use Strands\Hooks\HookProvider;
use Strands\Messages\Message;

interface LifecycleSessionManager extends IdentifiedSessionManager, HookProvider
{
    public function initializeSession(Agent $agent, bool $autoLoad = true, bool $autoSave = true): void;

    public function onRedaction(Agent $agent, Message $message): void;
}
