<?php

declare(strict_types=1);

namespace Strands\A2A;

use Strands\Agent\InvokeOptions;

interface TaskExecutor
{
    public function id(): string;

    public function execute(
        Task $task,
        ?InvokeOptions $options = null,
    ): TaskResult;
}
