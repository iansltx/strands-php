<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\Tool;

final class BidiAfterToolCallEvent extends BidiHookEvent
{
    /** @param array<string, mixed> $invocationState */
    public function __construct(
        BidiAgent $agent,
        public readonly ?Tool $selectedTool,
        public readonly ToolUseBlock $toolUse,
        public readonly array $invocationState,
        public ToolResultBlock $result,
        public readonly ?\Throwable $exception = null,
        public readonly ?string $cancelMessage = null,
    ) {
        parent::__construct($agent);
    }

    public function shouldReverseCallbacks(): bool
    {
        return true;
    }
}
