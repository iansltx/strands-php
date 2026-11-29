<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\CancellationSignal;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\Tool;

final class BeforeToolCallEvent extends HookEvent
{
    public readonly ?InvocationContext $invocationContext;
    public readonly ?CancellationSignal $cancellationSignal;

    public bool|string $cancel = false;
    public bool|string $cancelTool = false;

    public function __construct(
        public Agent $agent,
        public ToolUseBlock $toolUse,
        public ?Tool $selectedTool = null,
        public ?StateStore $invocationState = null,
        ?InvocationContext $invocationContext = null,
        ?CancellationSignal $cancellationSignal = null,
    ) {
        $this->invocationContext = $invocationContext ?? $agent->currentInvocationContext();
        $this->cancellationSignal = $cancellationSignal ?? $agent->currentCancellationSignal();
    }
}
