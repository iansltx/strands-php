<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\StateStore;
use Strands\Messages\Message;

final class MessageAddedEvent extends HookEvent
{
    public function __construct(
        public Agent $agent,
        public Message $message,
        public ?StateStore $invocationState = null,
    ) {
    }
}
