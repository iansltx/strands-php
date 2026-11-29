<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\Tool;

final class AfterToolCallEvent extends HookEvent
{
    public readonly ?InvocationContext $invocationContext;

    public bool $retry = false;

    public function __construct(
        public Agent $agent,
        public ToolUseBlock $toolUse,
        public ToolResultBlock $result,
        public ?Tool $selectedTool = null,
        public ?StateStore $invocationState = null,
        public ?\Throwable $error = null,
        public ?string $cancelMessage = null,
        public ?float $duration = null,
        ?InvocationContext $invocationContext = null,
    ) {
        $this->invocationContext = $invocationContext ?? $agent->currentInvocationContext();
    }

    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
