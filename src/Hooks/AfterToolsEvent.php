<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;

final class AfterToolsEvent extends HookEvent
{
    public readonly ?InvocationContext $invocationContext;

    /** @var bool|string|list<ContentBlock> */
    public bool|string|array $endTurn = false;

    public function __construct(
        public Agent $agent,
        public Message $message,
        public ?StateStore $invocationState = null,
    ) {
        $this->invocationContext = $agent->currentInvocationContext();
    }

    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
