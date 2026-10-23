<?php

declare(strict_types=1);

namespace Strands\Mcp;

interface McpTaskRuntime
{
    /** Monotonic time in seconds. */
    public function now(): float;

    public function sleep(int $milliseconds): void;
}
