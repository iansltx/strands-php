<?php

declare(strict_types=1);

namespace Strands\A2A;

use Generator;
use Strands\Agent\InvokeOptions;

interface TaskDispatcher
{
    public function dispatch(
        string $executorId,
        Task $task,
        ?InvokeOptions $options = null,
    ): TaskResult;

    /** @return Generator<int, A2AStreamEvent, mixed, TaskResult> */
    public function stream(
        string $executorId,
        Task $task,
        ?InvokeOptions $options = null,
    ): Generator;
}
