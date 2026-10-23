<?php

declare(strict_types=1);

namespace Strands\Mcp;

enum McpTaskStatus: string
{
    case Working = 'working';
    case InputRequired = 'input_required';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
