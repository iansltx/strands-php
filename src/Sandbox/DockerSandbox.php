<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Generator;
use Strands\Sandbox\Internal\RemoteSandboxArguments;

/**
 * Executes through docker exec in an existing running container, as upstream does.
 * Construction and destruction never create, stop, or remove the caller's container.
 *
 * Timeout/cancellation/release cleans up the local CLI through ProcessRunner. Killing
 * that client does not guarantee termination of a daemon-side container command.
 */
final class DockerSandbox extends PosixShellSandbox
{
    public readonly string $container;
    public readonly ?string $workingDir;

    public function __construct(
        private readonly DockerSandboxOptions $options,
        private readonly ProcessRunner $runner = new StreamProcess(),
    ) {
        $this->container = $options->container;
        $this->workingDir = $options->workingDir;
    }

    /** @inheritDoc */
    public function getTools(): array
    {
        return $this->remoteTools(sprintf('in Docker container "%s"', $this->container), $this->workingDir);
    }

    public function executeStreaming(string $command, ?ExecuteOptions $options = null): Generator
    {
        $options ??= new ExecuteOptions();
        RemoteSandboxArguments::validate($command, 'command');
        PosixShell::validateEnvKeys($options->env ?? []);
        $args = ['exec'];
        if ($this->options->user !== null) {
            $args[] = '--user';
            $args[] = $this->options->user;
        }
        $cwd = $options->cwd ?? $this->workingDir;
        if ($cwd !== null) {
            RemoteSandboxArguments::validate($cwd, 'cwd');
            $args[] = '-w';
            $args[] = $cwd;
        }
        foreach ($options->env ?? [] as $key => $value) {
            // These are literal argv values, not shell fragments or quoted strings.
            $args[] = '-e';
            $args[] = $key . '=' . $value;
        }
        // Even a dash-prefixed container is a positional operand, never a CLI flag.
        array_push($args, '--', $this->container, 'sh', '-c', $command);
        yield from $this->runner->stream('docker', $args, new StreamProcessOptions(
            timeout: $options->timeout,
            enoentMessage: 'docker is not installed or not on PATH',
            signal: $options->signal,
        ));
    }
}
