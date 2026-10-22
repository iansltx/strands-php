<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Generator;

interface ProcessRunner
{
    /**
     * @param list<string> $args Literal argv entries, never a shell command string.
     * @return Generator<int, StreamChunk|ExecutionResult, mixed, void>
     */
    public function stream(string $program, array $args = [], ?StreamProcessOptions $options = null): Generator;
}
