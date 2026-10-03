<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Models\Model;

/**
 * Configuration for the summarize method.
 *
 * model: model to use for summarization. When omitted, strategies fall back
 * to the agent's model.
 * systemPrompt: custom system prompt for the summarization model.
 */
final readonly class SummarizeConfig
{
    public function __construct(
        public ?Model $model = null,
        public ?string $systemPrompt = null,
    ) {
    }
}
