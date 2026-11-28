<?php

declare(strict_types=1);

namespace Strands\Middleware;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\StructuredOutputRequest;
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
        public ?StructuredOutputRequest $structuredOutputRequest = null,
        public readonly ?InvocationContext $invocationContext = null,
    ) {
    }

    /**
     * Shallow copy with only the supplied fields replaced. Null clears nullable fields.
     *
     * @param list<Message>|ContextField $messages
     * @param string|list<ContentBlock>|ContextField|null $systemPrompt
     * @param list<ToolSpec>|ContextField $toolSpecs
     */
    public function replace(
        array|ContextField $messages = ContextField::Unchanged,
        string|array|ContextField|null $systemPrompt = ContextField::Unchanged,
        array|ContextField $toolSpecs = ContextField::Unchanged,
        ToolChoice|ContextField|null $toolChoice = ContextField::Unchanged,
        StateStore|ContextField $invocationState = ContextField::Unchanged,
        Model|ContextField $model = ContextField::Unchanged,
        int|ContextField|null $projectedInputTokens = ContextField::Unchanged,
        int|ContextField $dynamicTrailingBlocks = ContextField::Unchanged,
        StructuredOutputRequest|ContextField|null $structuredOutputRequest = ContextField::Unchanged,
    ): self {
        return new self(
            agent: $this->agent,
            messages: $messages === ContextField::Unchanged ? $this->messages : $messages,
            systemPrompt: $systemPrompt === ContextField::Unchanged ? $this->systemPrompt : $systemPrompt,
            toolSpecs: $toolSpecs === ContextField::Unchanged ? $this->toolSpecs : $toolSpecs,
            toolChoice: $toolChoice === ContextField::Unchanged ? $this->toolChoice : $toolChoice,
            invocationState: $invocationState === ContextField::Unchanged ? $this->invocationState : $invocationState,
            model: $model === ContextField::Unchanged ? $this->model : $model,
            projectedInputTokens: $projectedInputTokens === ContextField::Unchanged ? $this->projectedInputTokens : $projectedInputTokens,
            dynamicTrailingBlocks: $dynamicTrailingBlocks === ContextField::Unchanged ? $this->dynamicTrailingBlocks : $dynamicTrailingBlocks,
            structuredOutputRequest: $structuredOutputRequest === ContextField::Unchanged ? $this->structuredOutputRequest : $structuredOutputRequest,
            invocationContext: $this->invocationContext,
        );
    }

    /** @param list<Message> $messages */
    public function withMessages(array $messages): self
    {
        return $this->replace(messages: $messages);
    }

    /** @param string|list<ContentBlock>|null $systemPrompt */
    public function withSystemPrompt(string|array|null $systemPrompt): self
    {
        return $this->replace(systemPrompt: $systemPrompt);
    }

    /** @param list<ToolSpec> $toolSpecs */
    public function withToolSpecs(array $toolSpecs): self
    {
        return $this->replace(toolSpecs: $toolSpecs);
    }

    public function withToolChoice(?ToolChoice $toolChoice): self
    {
        return $this->replace(toolChoice: $toolChoice);
    }

    public function withInvocationState(StateStore $invocationState): self
    {
        return $this->replace(invocationState: $invocationState);
    }

    public function withModel(Model $model): self
    {
        return $this->replace(model: $model);
    }

    public function withProjectedInputTokens(?int $projectedInputTokens): self
    {
        return $this->replace(projectedInputTokens: $projectedInputTokens);
    }

    public function withDynamicTrailingBlocks(int $dynamicTrailingBlocks): self
    {
        return $this->replace(dynamicTrailingBlocks: $dynamicTrailingBlocks);
    }

    public function withStructuredOutputRequest(?StructuredOutputRequest $structuredOutputRequest): self
    {
        return $this->replace(structuredOutputRequest: $structuredOutputRequest);
    }
}
