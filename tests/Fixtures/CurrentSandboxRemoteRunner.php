<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Generator;
use Strands\Sandbox\ExecutionResult;
use Strands\Sandbox\ProcessRunner;
use Strands\Sandbox\StreamChunk;
use Strands\Sandbox\StreamProcessOptions;
use Throwable;

/** @internal Deterministic CLI responses and observable generator cleanup; never runs a process. */
final class CurrentSandboxRemoteRunner implements ProcessRunner
{
    /** @var list<array{program: string, args: list<string>, options: StreamProcessOptions|null}> */
    public array $calls = [];

    /** @var list<int> */
    public array $closed = [];

    /** @var list<array{events: list<StreamChunk|ExecutionResult>, error: Throwable|null}> */
    private array $responses = [];

    /** @param list<StreamChunk|ExecutionResult> $events */
    public function enqueue(array $events, ?Throwable $error = null): void
    {
        $this->responses[] = ['events' => $events, 'error' => $error];
    }

    public function stream(string $program, array $args = [], ?StreamProcessOptions $options = null): Generator
    {
        $index = count($this->calls);
        $this->calls[] = ['program' => $program, 'args' => $args, 'options' => $options];
        $response = array_shift($this->responses) ?? ['events' => [new ExecutionResult(0, '', '')], 'error' => null];
        try {
            yield from $response['events'];
            if ($response['error'] !== null) {
                throw $response['error'];
            }
        } finally {
            $this->closed[] = $index;
        }
    }
}
