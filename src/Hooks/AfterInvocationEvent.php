<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\AgentResult;
use Strands\Agent\StateStore;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\TelemetryContext;

final class AfterInvocationEvent extends HookEvent implements ContinuationHost
{
    use AcceptsContinuation;

    public readonly ?InvocationContext $invocationContext;
    public readonly ?TelemetryContext $telemetryContext;

    /** @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|null $resume */
    public function __construct(
        public Agent $agent,
        public Message $message,
        public ?AgentResult $result = null,
        public ?StateStore $invocationState = null,
        public string|ContentBlock|array|null $resume = null,
        public ?\Throwable $error = null,
    ) {
        $this->invocationContext = $agent->currentInvocationContext();
        $this->telemetryContext = CurrentContext::current();
    }

    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
