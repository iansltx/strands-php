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
    ) {
    }
}
