<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Messages\Message;

final class BeforeEventLoopCycleEvent extends HookEvent
{
    /** @param list<Message> $messages */
    public function __construct(
        public readonly Agent $agent,
        public readonly string $cycleId,
        public readonly array $messages,
    ) {
    }
}
