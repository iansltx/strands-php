<?php

declare(strict_types=1);

namespace Strands\Middleware;

use Strands\Agent\Agent;
use Strands\Agent\StateStore;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolSpec;

/**
 * Context passed to InvokeModelStage middleware.
 *
 * The collection fields (messages, systemPrompt, toolSpecs, toolChoice) are defensive
 * copies, so middleware cannot accidentally mutate agent state. ``invocationState`` and
 * ``model`` are instead shared by reference: ``invocationState`` is the live store hooks and
 * tools write to during streaming, and ``model`` is the model this call invokes (it starts
 * as ``agent.model``; middleware may replace it per call).
 *
 * Like the upstream dataclass, the properties are publicly writable so middleware (or the
 * stage executor replaying a modified context) can swap e.g. the model between calls.
 */
final class InvokeModelContext
{
    /**
     * @param list<Message> $messages Defensive copy of the agent's message history for this call.
     * @param string|list<ContentBlock>|null $systemPrompt Defensive copy of the system prompt for this call.
     * @param list<ToolSpec> $toolSpecs Defensive copy of the tool specs exposed to the model.
     * @param StateStore $invocationState Shared by reference (the live invocation store).
     * @param Model $model Shared by reference; middleware may replace it per call.
     */
    public function __construct(
        public Agent $agent,
        public array $messages,
        public string|array|null $systemPrompt,
        public array $toolSpecs,
        public ?ToolChoice $toolChoice,
        public StateStore $invocationState,
        public Model $model,
        public ?int $projectedInputTokens = null,
        public int $dynamicTrailingBlocks = 0,
    ) {
    }
}
