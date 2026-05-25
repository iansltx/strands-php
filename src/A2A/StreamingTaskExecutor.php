<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
use Strands\Agent\InvokeOptions;

interface StreamingTaskExecutor extends TaskExecutor
{
    /** @return Generator<int, A2AStreamEvent, mixed, TaskResult> */
    public function stream(
        Task $task,
        ?InvokeOptions $options = null,
    ): Generator;
}
