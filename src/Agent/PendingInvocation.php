<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\StructuredOutputRequest;

final readonly class PendingInvocation
{
    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>}|null $input
     * @param array<string, mixed> $invocationState
     * @param StructuredOutputRequest|null $structuredOutputRequest
     * @param list<ToolResultBlock> $toolResults
     * @param list<ToolUseBlock> $remainingToolUses
     * @param PendingInvocation|null $resumedFrom For the `agent_stream` stage: the invocation this
     *   one is replaying. An agent-stream middleware interrupt halts a whole pass, so resuming it
     *   means re-running that pass — either the resume-mode invocation that was in flight
     *   (`resumedFrom`) or the fresh-mode one rebuilt from `input`/`options` when there is none.
     */
    public function __construct(
        public string $stage,
        public Snapshot $snapshot,
        public string|ContentBlock|array|null $input = null,
        public ?InvokeOptions $options = null,
        public array $invocationState = [],
        public int $iteration = 1,
        public ?StructuredOutputRequest $structuredOutputRequest = null,
        public ?Message $lastMessage = null,
        public mixed $structuredOutput = null,
        public array $toolResults = [],
        public array $remainingToolUses = [],
        public ?PendingInvocation $resumedFrom = null,
        public ?InvocationContext $invocationContext = null,
        public bool $structuredOutputRetry = false,
    ) {
    }
}
