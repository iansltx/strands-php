<?php

declare(strict_types=1);

namespace Strands\Injection;

use Strands\Agent\Agent;
use Strands\Agent\StateStore;
use Strands\Messages\Message;

final readonly class InjectionContext
{
    /** @param list<Message> $messages */
    public function __construct(public array $messages, public StateStore $state, public Agent $agent)
    {
    }
}
