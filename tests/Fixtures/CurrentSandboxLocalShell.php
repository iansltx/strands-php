<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Generator;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\NotASandboxLocalEnvironment;
use Strands\Sandbox\PosixShellSandbox;

/** @internal Real shell fixture exercising inherited filesystem and code operations. */
final class CurrentSandboxLocalShell extends PosixShellSandbox
{
    public function __construct(private readonly string $directory)
    {
    }

    public function executeStreaming(string $command, ?ExecuteOptions $options = null): Generator
    {
        $options ??= new ExecuteOptions();
        yield from (new NotASandboxLocalEnvironment())->executeStreaming($command, new ExecuteOptions(
            timeout: $options->timeout ?? 3,
            cwd: $options->cwd ?? $this->directory,
            env: $options->env,
            signal: $options->signal,
        ));
    }
}
