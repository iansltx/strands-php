<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\StateStore;
use Strands\Messages\Message;

final class BeforeInvocationEvent extends HookEvent
{
    /** @param list<Message>|null $messages */
    public function __construct(
        public Agent $agent,
        public ?StateStore $invocationState = null,
        public ?array $messages = null,
        public bool|string $cancel = false,
    ) {
    }
}
