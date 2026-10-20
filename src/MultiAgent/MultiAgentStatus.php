<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

enum MultiAgentStatus: string
{
    case Pending = 'pending';
    case Dispatched = 'dispatched';
    case Executing = 'executing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Interrupted = 'interrupted';
}
