<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Tools\Tool;
use Strands\Tools\ToolChoice;

final readonly class InvokeOptions
{
    /**
     * @param list<Tool|callable|AgentBase|iterable<mixed>>|null $tools
     * @param string|array<string, mixed>|null $structuredOutputSchema JSON Schema, JSON Schema string, or DTO class-string.
     * @param array<string, mixed> $invocationState
     */
    public function __construct(
        public ?array $tools = null,
        public ?ToolChoice $toolChoice = null,
        public string|array|null $structuredOutputSchema = null,
        public array $invocationState = [],
        public ?string $structuredOutputPrompt = null,
        public bool $useNativeStructuredOutput = true,
        public ?Limits $limits = null,
        public ?CancellationSignal $cancellationSignal = null,
        public mixed $idempotencyToken = null,
        public ?InvocationContext $invocationContext = null,
    ) {
    }

    /** @internal Forward per-node cancellation while preserving the request's options. */
    public function withCancellationSignal(CancellationSignal $signal): self
    {
        return new self(
            tools: $this->tools,
            toolChoice: $this->toolChoice,
            structuredOutputSchema: $this->structuredOutputSchema,
            invocationState: $this->invocationState,
            structuredOutputPrompt: $this->structuredOutputPrompt,
            useNativeStructuredOutput: $this->useNativeStructuredOutput,
            limits: $this->limits,
            cancellationSignal: $signal,
            idempotencyToken: $this->idempotencyToken,
            invocationContext: $this->invocationContext,
        );
    }
}
