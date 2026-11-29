<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Agent\CancellationSignal;
use Strands\Messages\ContentBlock;
use Strands\Tools\ToolSpec;

final readonly class SummarizeOptions
{
    /**
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param list<ToolSpec> $toolSpecs
     * @param list<string> $deferredTools
     */
    public function __construct(
        public string|array|null $systemPrompt = null,
        public array $toolSpecs = [],
        public ?string $instructions = null,
        public ?CancellationSignal $cancellationSignal = null,
        public array $deferredTools = [],
    ) {
    }

    /** @internal */
    public function streamOptions(): StreamOptions
    {
        return new StreamOptions(
            systemPrompt: $this->systemPrompt,
            toolSpecs: $this->toolSpecs,
            cancellationSignal: $this->cancellationSignal,
            deferredTools: $this->deferredTools,
        );
    }
}
