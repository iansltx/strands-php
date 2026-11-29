<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Strands\Messages\ToolUseBlock;

/** @internal The granular text and completed calls for one Responses delegation. */
final class OpenAILiveDelegation
{
    /** @var array<string, string|null> */
    public array $textIds = [];
    /** @var list<ToolUseBlock> */
    public array $tools = [];

    public function __construct(public readonly string $responseId)
    {
    }
}
