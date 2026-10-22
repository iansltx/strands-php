<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Generator;
use Strands\Sandbox\ExecutionResult;
use Strands\Sandbox\ProcessRunner;
use Strands\Sandbox\StreamChunk;
use Strands\Sandbox\StreamProcessOptions;

/** @internal Unique recording runner: no subprocesses or global function overrides. */
final class CurrentSandboxLocalRecordingRunner implements ProcessRunner
{
    /** @var list<array{program: string, args: list<string>, options: StreamProcessOptions|null}> */
    public array $calls = [];

    public function stream(string $program, array $args = [], ?StreamProcessOptions $options = null): Generator
    {
        $this->calls[] = ['program' => $program, 'args' => $args, 'options' => $options];
        yield new StreamChunk('fake');
        yield new ExecutionResult(0, 'fake', '');
    }
}
