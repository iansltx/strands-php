<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Messages\ContentBlock;

interface AgentBase
{
    public function id(): string;

    public function name(): string;

    public function description(): ?string;

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     */
    public function invoke(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): AgentResult;
}
