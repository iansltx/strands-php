<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final readonly class OpenAILiveDelegationConfig
{
    /**
     * @param array<string, mixed>|null $reasoning
     * @param array<string, mixed>|null $text
     */
    public function __construct(
        public string $modelId,
        public ?string $systemPrompt = null,
        public ?int $maxOutputTokens = null,
        public ?array $reasoning = null,
        public ?array $text = null,
        public ?string $serviceTier = null,
    ) {
        if ($modelId === '' || ($maxOutputTokens !== null && $maxOutputTokens < 1)) {
            throw new \InvalidArgumentException('OpenAI Live delegation requires a model ID and a positive output token limit if supplied.');
        }
    }

    /**
     * @param list<ToolSpec> $tools
     * @return array<string, mixed>
     */
    public function wire(?string $systemPrompt, array $tools): array
    {
        return ['type' => 'responses', 'responses' => Json::omitNull([
            'model' => $this->modelId,
            'instructions' => $this->systemPrompt ?? $systemPrompt,
            'max_output_tokens' => $this->maxOutputTokens,
            'reasoning' => $this->reasoning,
            'text' => $this->text,
            'service_tier' => $this->serviceTier,
            'tools' => array_map(static fn (ToolSpec $tool): array => [
                'type' => 'function', 'name' => $tool->name, 'description' => $tool->description,
                'parameters' => $tool->inputSchema['json'] ?? $tool->inputSchema, 'strict' => false,
            ], $tools),
        ])];
    }
}
