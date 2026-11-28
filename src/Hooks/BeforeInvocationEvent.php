<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Messages\Message;

final class BeforeInvocationEvent extends HookEvent
{
    public readonly ?InvocationContext $invocationContext;

    /** @param list<Message>|null $messages */
    public function __construct(
        public Agent $agent,
        public ?StateStore $invocationState = null,
        public ?array $messages = null,
        public bool|string $cancel = false,
    ) {
        $this->invocationContext = $agent->currentInvocationContext();
    }
}
