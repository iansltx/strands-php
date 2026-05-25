<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\Tool;

final class BidiBeforeToolCallEvent extends BidiHookEvent
{
    /** @param array<string, mixed> $invocationState */
    public function __construct(
        BidiAgent $agent,
        public ?Tool $selectedTool,
        public ToolUseBlock $toolUse,
        public array $invocationState = [],
        public bool|string $cancelTool = false,
    ) {
        parent::__construct($agent);
    }
}
