<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Generator;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\ExecutionResult;
use Strands\Sandbox\PosixShellSandbox;
use Strands\Sandbox\StreamChunk;

/** @internal Deterministic shell protocol fixture, including invalid backend replies. */
final class CurrentSandboxLocalProtocolSandbox extends PosixShellSandbox
{
    public string $command = '';
    public ?ExecuteOptions $options = null;

    /** @param list<StreamChunk|ExecutionResult> $events */
    public function __construct(public array $events)
    {
    }

    public function executeStreaming(string $command, ?ExecuteOptions $options = null): Generator
    {
        $this->command = $command;
        $this->options = $options;
        yield from $this->events;
    }
}
