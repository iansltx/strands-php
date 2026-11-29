<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolSpec;

final readonly class StreamOptions
{
    /**
     * @param string|list<\Strands\Messages\ContentBlock>|null $systemPrompt
     * @param list<ToolSpec> $toolSpecs
     * @param list<string> $deferredTools Tool names whose full schemas are loaded on demand.
     */
    public function __construct(
        public string|array|null $systemPrompt = null,
        public array $toolSpecs = [],
        public ?ToolChoice $toolChoice = null,
        public ?StateStore $modelState = null,
        public ?StructuredOutputRequest $structuredOutput = null,
        public ?string $sessionId = null,
        public int $dynamicTrailingBlocks = 0,
        public ?\Strands\Agent\CancellationSignal $cancellationSignal = null,
        public ?string $invocationId = null,
        public ?InvocationContext $invocationContext = null,
        public array $deferredTools = [],
    ) {
    }

    public function withDynamicTrailingBlocks(int $dynamicTrailingBlocks): self
    {
        return new self(
            systemPrompt: $this->systemPrompt,
            toolSpecs: $this->toolSpecs,
            toolChoice: $this->toolChoice,
            modelState: $this->modelState,
            structuredOutput: $this->structuredOutput,
            sessionId: $this->sessionId,
            dynamicTrailingBlocks: $dynamicTrailingBlocks,
            cancellationSignal: $this->cancellationSignal,
            invocationId: $this->invocationId,
            invocationContext: $this->invocationContext,
            deferredTools: $this->deferredTools,
        );
    }

    /** @param string|list<\Strands\Messages\ContentBlock>|null $systemPrompt */
    public function withSystemPrompt(string|array|null $systemPrompt): self
    {
        return clone($this, ['systemPrompt' => $systemPrompt]);
    }

    public function withStructuredOutput(StructuredOutputRequest $request): self
    {
        return clone($this, ['structuredOutput' => $request]);
    }

    /**
     * @param list<ToolSpec> $toolSpecs
     * @param list<string>|null $deferredTools Null retains the original deferred tools.
     */
    public function withTools(array $toolSpecs, ?ToolChoice $toolChoice, ?array $deferredTools = null): self
    {
        return new self(
            $this->systemPrompt,
            $toolSpecs,
            $toolChoice,
            $this->modelState,
            $this->structuredOutput,
            $this->sessionId,
            $this->dynamicTrailingBlocks,
            $this->cancellationSignal,
            $this->invocationId,
            $this->invocationContext,
            $deferredTools ?? $this->deferredTools,
        );
    }
}
