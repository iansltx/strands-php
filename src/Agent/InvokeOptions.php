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
}
