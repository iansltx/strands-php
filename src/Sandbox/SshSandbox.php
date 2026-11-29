<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Generator;
use Strands\Sandbox\Internal\RemoteSandboxArguments;

/**
 * Stateless OpenSSH execution against a POSIX remote shell. Every call starts a
 * fresh BatchMode client; authentication and normal trusted SSH configuration
 * remain the caller's responsibility. The additional-option allowlist does not
 * disable the client's existing system/user configuration.
 *
 * ProcessRunner cleans up the local client on timeout/cancellation/release; that
 * alone cannot guarantee termination of a command already running on the server.
 */
final class SshSandbox extends PosixShellSandbox
{
    public readonly string $host;
    public readonly string $workingDir;

    public function __construct(
        private readonly SshSandboxOptions $options,
        private readonly ProcessRunner $runner = new StreamProcess(),
    ) {
        $this->host = $options->host;
        $this->workingDir = $options->workingDir;
    }

    /** @inheritDoc */
    public function getTools(): array
    {
        return $this->remoteTools(sprintf('on host "%s"', $this->host), $this->workingDir);
    }

    public function executeStreaming(string $command, ?ExecuteOptions $options = null): Generator
    {
        $options ??= new ExecuteOptions();
        RemoteSandboxArguments::validate($command, 'command');
        $cwd = $options->cwd ?? $this->workingDir;
        RemoteSandboxArguments::validate($cwd, 'cwd');
        // A bare `cd ... && command` guards only the first statement of a script.
        // Explicit exit keeps every statement out of the wrong working directory.
        $remoteCommand = 'cd ' . PosixShell::quotePath($cwd) . ' || exit; '
            . PosixShell::buildShellEnvPrefix($options->env) . $command;
        $args = [
            '-o',
            'StrictHostKeyChecking=' . ($this->options->allowUnknownHosts ? 'no' : 'accept-new'),
            '-o',
            'BatchMode=yes',
            '-p',
            (string) $this->options->port,
        ];
        if ($this->options->identityFile !== null && $this->options->identityFile !== '') {
            $args[] = '-i';
            $args[] = $this->options->identityFile;
        }
        foreach ($this->options->sshOptions as $option) {
            $args[] = '-o';
            $args[] = $option;
        }
        // OpenSSH uses the first value, so explicit caller logging options take precedence.
        array_push($args, '-o', 'LogLevel=ERROR');
        // No host or remote command text is ever interpolated into a local shell.
        array_push($args, '--', $this->host, $remoteCommand);
        yield from $this->runner->stream('ssh', $args, new StreamProcessOptions(
            timeout: $options->timeout,
            enoentMessage: 'ssh is not installed or not on PATH',
            signal: $options->signal,
        ));
    }
}
