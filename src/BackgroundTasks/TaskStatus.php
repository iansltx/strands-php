<?php

declare(strict_types=1);

namespace Strands\BackgroundTasks;

enum TaskStatus: string
{
    case Queued = 'queued';
    case Working = 'working';
    case InputRequired = 'input_required';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return $this === self::Completed || $this === self::Failed || $this === self::Cancelled;
    }
}
