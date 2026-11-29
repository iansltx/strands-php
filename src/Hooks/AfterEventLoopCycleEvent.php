<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Messages\Message;

final class AfterEventLoopCycleEvent extends HookEvent
{
    public function __construct(
        public readonly Agent $agent,
        public readonly string $cycleId,
        public readonly ?Message $message = null,
        public readonly ?Message $toolResult = null,
        public readonly ?\Throwable $error = null,
    ) {
    }

    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
