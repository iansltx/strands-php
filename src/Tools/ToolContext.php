<?php

declare(strict_types=1);

namespace Strands\Tools;

use Strands\Agent\Agent;
use Strands\Agent\StateStore;
use Strands\Agent\CancellationSignal;
use Strands\Messages\ToolUseBlock;

final readonly class ToolContext
{
    public function __construct(
        public ToolUseBlock $toolUse,
        public Agent $agent,
        public StateStore $invocationState,
        public ?CancellationSignal $cancellationSignal = null,
    ) {
    }
}
