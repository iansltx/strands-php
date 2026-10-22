<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Generator;
use LogicException;
use Strands\Sandbox\ProcessRunner;
use Strands\Sandbox\StreamProcess;
use Strands\Sandbox\StreamProcessOptions;

/**
 * @internal Local transport emulation for shell-protocol tests, NOT Docker or SSH.
 * Executes only the extracted POSIX command via the real local process runner.
 */
final class CurrentSandboxRemoteLocalRunner implements ProcessRunner
{
    /** @var list<array{program: string, args: list<string>, options: StreamProcessOptions|null}> */
    public array $calls = [];

    public function __construct(private readonly string $defaultWorkingDir)
    {
    }

    public function stream(string $program, array $args = [], ?StreamProcessOptions $options = null): Generator
    {
        $this->calls[] = ['program' => $program, 'args' => $args, 'options' => $options];
        $options ??= new StreamProcessOptions();
        $cwd = $this->defaultWorkingDir;
        $environment = [];
        if ($program === 'docker') {
            if (($args[0] ?? null) !== 'exec') {
                throw new LogicException('The local fixture supports only docker exec framing');
            }
            $index = 1;
            while (isset($args[$index]) && $args[$index] !== '--') {
                $flag = $args[$index++];
                $value = $args[$index++] ?? throw new LogicException('Missing Docker option value');
                if ($flag === '-w') {
                    $cwd = $value;
                } elseif ($flag === '-e') {
                    $pair = explode('=', $value, 2);
                    if (count($pair) !== 2) {
                        throw new LogicException('Invalid Docker environment argument');
                    }
                    $environment[$pair[0]] = $pair[1];
                } elseif ($flag !== '--user') {
                    throw new LogicException('Unexpected Docker option');
                }
                // --user is inspected by argv tests, not emulated as a local privilege change.
            }
            if (count($args) !== $index + 5 || ($args[$index + 2] ?? null) !== 'sh' || ($args[$index + 3] ?? null) !== '-c') {
                throw new LogicException('Invalid Docker command framing');
            }
            $command = $args[$index + 4];
        } elseif ($program === 'ssh') {
            if (count($args) < 3 || $args[count($args) - 3] !== '--') {
                throw new LogicException('Invalid SSH destination framing');
            }
            $command = $args[count($args) - 1];
        } else {
            throw new LogicException('This fixture never launches a Docker or SSH client');
        }
        yield from (new StreamProcess())->stream('sh', ['-c', $command], new StreamProcessOptions(
            timeout: $options->timeout ?? 3,
            cwd: $cwd,
            env: array_replace(getenv(), $environment),
            signal: $options->signal,
        ));
    }
}
