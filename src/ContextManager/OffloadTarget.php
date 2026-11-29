<?php

declare(strict_types=1);

namespace Strands\ContextManager;

/**
 * What an offload strategy targets. Mirrors the upstream string literals,
 * as a strongly typed enumeration.
 */
enum OffloadTarget: string
{
    case Any = '*';
    case ToolResults = 'tool_results';
    case ToolResultErrors = 'tool_result_errors';
    case AssistantText = 'assistant_text';
    case UserText = 'user_text';
    case Media = 'media';
}
