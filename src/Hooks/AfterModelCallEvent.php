<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\StreamResult;

final class AfterModelCallEvent extends HookEvent
{
    public readonly ?InvocationContext $invocationContext;

    public bool $retry = false;

    public function __construct(
        public Agent $agent,
        public ?Message $message = null,
        public ?StopReason $stopReason = null,
        public ?StateStore $invocationState = null,
        public ?\Throwable $error = null,
        public int $attemptCount = 1,
        public ?StreamResult $result = null,
    ) {
        $this->invocationContext = $agent->currentInvocationContext();
    }

    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
