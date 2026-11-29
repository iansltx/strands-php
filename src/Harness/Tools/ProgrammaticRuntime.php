<?php

declare(strict_types=1);

namespace Strands\Harness\Tools;

use Amp\Cancellation;

interface ProgrammaticRuntime
{
    /**
     * @param list<string> $externalTools
     * @param \Closure(string, array<string, mixed>, Cancellation): mixed $invokeTool
     */
    public function run(string $code, array $externalTools, \Closure $invokeTool, ?Cancellation $cancellation = null): string;
}
