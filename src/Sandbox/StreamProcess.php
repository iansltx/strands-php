<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Generator;
use Strands\Sandbox\Internal\Executable;
use Strands\Sandbox\Internal\Utf8Decoder;

use function Amp\delay;

/**
 * Real proc_open supervision. Streams observed pipe readiness order (there is no
 * total write order across separate OS pipes), then exactly one final result.
 *
 * Deadlines are wall-clock, checked while advancing the synchronous generator.
 * Release an abandoned generator to run its finally block. POSIX cleanup kills
 * the process group, including on root exit, then reaps the root. A descendant
 * that creates its own session can escape: this is not security isolation.
 * POSIX requires ext-posix, not a Linux-specific setsid executable; pcntl is optional.
 *
 * Windows cleanup is BEST EFFORT: taskkill /T can traverse descendants only while
 * the root still exists. Descendants surviving a completed root are not guaranteed
 * to be terminated. A Windows Job Object backend would be needed for that guarantee.
 */
final class StreamProcess implements ProcessRunner
{
    public function stream(string $program, array $args = [], ?StreamProcessOptions $options = null): Generator
    {
        $options ??= new StreamProcessOptions();
        self::validateInput($program, $args, $options);
        if ($options->signal?->isCancelled()) {
            throw new SandboxAbortError();
        }
        if ($options->cwd !== null && !is_dir($options->cwd)) {
            throw new SandboxError("Working directory not found: {$options->cwd}");
        }
        $executable = Executable::resolve($program, $options->cwd, $options->env);
        if ($executable === null) {
            if ($options->enoentMessage !== null) {
                yield new ExecutionResult(127, '', $options->enoentMessage);
                return;
            }
            throw new SandboxError("Program not found: {$program}");
        }
        $windows = PHP_OS_FAMILY === 'Windows';
        if (!$windows && (!function_exists('posix_setsid') || !function_exists('posix_kill'))) {
            throw new SandboxError('The POSIX extension is required to supervise local process groups on this platform');
        }
        $argv = $windows ? [$executable, ...$args] : self::posixCommand($executable, $args);
        $process = null;
        $pid = null;
        $pipes = [];
        $temporary = [];
        $stdout = '';
        $stderr = '';
        $decoders = [1 => new Utf8Decoder(), 2 => new Utf8Decoder()];
        $exitCode = null;
        $timedOut = false;
        $aborted = false;
        $drainDeadline = null;
        $launchFailure = null;
        $started = self::now();
        $deadline = $options->timeout === null ? null : $started + $options->timeout;
        try {
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            if ($windows) {
                // PHP cannot make anonymous Windows pipes nonblocking or select() them.
                // Separate file handles provide bounded, incremental reads without deadlock.
                foreach ([1, 2] as $channel) {
                    $file = self::temporaryFile();
                    $temporary[$channel] = $file;
                    $uri = stream_get_meta_data($file)['uri'] ?? null;
                    if (!is_string($uri)) {
                        throw new SandboxError('Unable to locate subprocess I/O file');
                    }
                    $descriptors[$channel] = ['file', $uri, 'wb'];
                }
                if ($options->input !== null) {
                    $file = self::temporaryFile();
                    $temporary[0] = $file;
                    self::writeInputFile($file, $options->input);
                    $descriptors[0] = $file;
                }
            }
            if (!$windows) {
                // Keep the supervisor's startup environment separate from the target's.
                // Extra regular-file descriptors do not hold stdout/stderr pipes open.
                $temporary[3] = self::temporaryFile();
                $temporary[4] = self::temporaryFile();
                self::writeInputFile($temporary[4], serialize($options->env ?? getenv()));
                $descriptors[3] = $temporary[3];
                $descriptors[4] = $temporary[4];
            }
            $process = @proc_open(
                $argv,
                $descriptors,
                $pipes,
                $options->cwd,
                $windows ? $options->env : [],
                ['bypass_shell' => true],
            );
            if (!is_resource($process)) {
                throw new SandboxError('Unable to start process: ' . (error_get_last()['message'] ?? $program));
            }
            $status = proc_get_status($process);
            $pid = $status['pid'];
            if ($windows) {
                foreach ([1, 2] as $channel) {
                    $pipes[$channel] = $temporary[$channel];
                }
            } else {
                foreach ($pipes as $pipe) {
                    if (!stream_set_blocking($pipe, false)) {
                        throw new SandboxError('Unable to make subprocess pipes nonblocking');
                    }
                }
            }
            $inputOffset = 0;
            if (!$windows && $options->input === '') {
                fclose($pipes[0]);
                unset($pipes[0]);
            }
            while (true) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    if ($exitCode === null) {
                        $exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
                    }
                    if ($drainDeadline === null) {
                        // Descendants can hold the pipe write-ends open after a
                        // successful root exit. Kill them before waiting for EOF.
                        self::terminate($process, $pid, $windows);
                        $drainDeadline = self::now() + 0.5;
                    }
                } elseif ($drainDeadline === null) {
                    // Time spent by a paused consumer is not an execution timeout
                    // for a process that has already exited.
                    $aborted = $options->signal?->isCancelled() ?? false;
                    $timedOut = $deadline !== null && self::now() >= $deadline;
                    if ($aborted || $timedOut) {
                        self::terminate($process, $pid, $windows);
                        $drainDeadline = self::now() + 0.5;
                    }
                }
                $progress = false;
                foreach ([1 => StreamType::Stdout, 2 => StreamType::Stderr] as $channel => $streamType) {
                    if ($windows) {
                        // Clear EOF from an earlier read; the child may since have appended bytes.
                        fseek($pipes[$channel], 0, SEEK_CUR);
                    }
                    $bytes = fread($pipes[$channel], 65536);
                    if ($bytes === false) {
                        throw new SandboxError("Failed to read subprocess {$streamType->value}");
                    }
                    $progress = $progress || $bytes !== '';
                    if ($bytes !== '' && $drainDeadline !== null) {
                        $drainDeadline = self::now() + 0.5;
                    }
                    $text = $decoders[$channel]->decode($bytes);
                    if ($text !== '') {
                        if ($channel === 1) {
                            $stdout .= $text;
                        } else {
                            $stderr .= $text;
                        }
                        yield new StreamChunk($text, $streamType);
                    }
                }
                if (!$windows && $options->input !== null && isset($pipes[0])) {
                    // Pump stdin alongside stdout/stderr; a large input or early exit must not block.
                    $written = @fwrite($pipes[0], substr($options->input, $inputOffset, 8192));
                    if ($written !== false) {
                        $inputOffset += $written;
                        $progress = $progress || $written > 0;
                    }
                    if ($written === false || $inputOffset >= strlen($options->input) || !$status['running']) {
                        fclose($pipes[0]);
                        unset($pipes[0]);
                    }
                }
                $drained = $windows ? !$progress : feof($pipes[1]) && feof($pipes[2]);
                if (!$status['running'] && $drained) {
                    break;
                }
                if (!$progress && $drainDeadline !== null && self::now() >= $drainDeadline) {
                    break;
                }
                if (!$progress) {
                    $wait = $deadline !== null && $drainDeadline === null
                        ? min(0.01, max(0.000001, $deadline - self::now()))
                        : 0.01;
                    delay($wait);
                }
            }
            foreach ([1 => StreamType::Stdout, 2 => StreamType::Stderr] as $channel => $streamType) {
                $tail = $decoders[$channel]->decode('', final: true);
                if ($tail !== '') {
                    if ($channel === 1) {
                        $stdout .= $tail;
                    } else {
                        $stderr .= $tail;
                    }
                    yield new StreamChunk($tail, $streamType);
                }
            }
            if (!$windows && !$aborted && !$timedOut) {
                $launchFailure = self::readLaunchFailure($temporary[3]);
            }
        } finally {
            if (is_resource($process) && $pid !== null) {
                // POSIX group cleanup is idempotent; Windows remains best effort.
                self::terminate($process, $pid, $windows);
            }
            foreach ([...$pipes, ...$temporary] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                $closedCode = proc_close($process);
                if ($exitCode === null || $exitCode < 0) {
                    $exitCode = $closedCode;
                }
            }
        }
        if ($aborted) {
            throw new SandboxAbortError();
        }
        if ($timedOut) {
            throw new SandboxTimeoutError($options->timeout, $stdout, $stderr);
        }

        if ($launchFailure !== null) {
            if ($launchFailure['kind'] === 'exec' && $launchFailure['code'] === 2 && $options->enoentMessage !== null) {
                yield new ExecutionResult(127, '', $options->enoentMessage);
                return;
            }
            throw new SandboxError("Unable to execute {$program}: {$launchFailure['message']}");
        }

        // Cleanup precedes the final yield, even when the caller retains the generator.
        yield new ExecutionResult($exitCode !== null && $exitCode >= 0 ? $exitCode : 1, $stdout, $stderr);
    }

    /**
     * @param list<string> $args
     * @return list<string>
     */
    private static function posixCommand(string $executable, array $args): array
    {
        // -n ignores PHPRC, PHP_INI_SCAN_DIR, auto_prepend_file, and target ini
        // directives. Load only POSIX when it is a shared module rather than built in.
        $command = [PHP_BINARY, '-n', '-d', 'register_argc_argv=1', '-d', 'display_errors=stderr'];
        $directory = ini_get('extension_dir');
        $module = is_string($directory) ? $directory . '/posix.' . PHP_SHLIB_SUFFIX : '';
        if ($module !== '' && is_file($module)) {
            $command[] = '-d';
            $command[] = 'extension=' . $module;
        }

        return [...$command, __DIR__ . '/Internal/posix-process.php', $executable, ...$args];
    }

    /**
     * @param resource $file
     * @return array{kind: string, code: int, message: string}|null
     */
    private static function readLaunchFailure($file): ?array
    {
        rewind($file);
        $data = stream_get_contents($file);
        if ($data === false || $data === '') {
            return ['kind' => 'launch', 'code' => 0, 'message' => 'Supervisor exited before attempting exec'];
        }
        $ready = false;
        foreach (explode("\n", rtrim($data, "\n")) as $line) {
            if ($line === 'ready') {
                $ready = true;
                continue;
            }
            $error = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (
                !is_array($error) || !is_string($error['kind'] ?? null) || !is_int($error['code'] ?? null)
                || !is_string($error['message'] ?? null)
            ) {
                throw new SandboxError('Invalid supervisor launch-status record');
            }

            return ['kind' => $error['kind'], 'code' => $error['code'], 'message' => $error['message']];
        }
        if (!$ready) {
            throw new SandboxError('Missing supervisor launch-status record');
        }

        return null;
    }

    private static function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    /**
     * @param list<string> $args
     */
    private static function validateInput(string $program, array $args, StreamProcessOptions $options): void
    {
        foreach ([$program, ...$args, $options->cwd ?? ''] as $value) {
            if (!is_string($value) || str_contains($value, "\0")) {
                throw new \InvalidArgumentException('Process arguments must be strings without NUL bytes');
            }
        }
        if ($program === '') {
            throw new \InvalidArgumentException('Process program must not be empty');
        }
        foreach ($options->env ?? [] as $key => $value) {
            if (
                !is_string($key) || $key === '' || str_contains($key, '=') || str_contains($key, "\0")
                || !is_string($value) || str_contains($value, "\0")
            ) {
                throw new \InvalidArgumentException('Invalid subprocess environment');
            }
        }
    }

    /** @return resource */
    private static function temporaryFile()
    {
        return tmpfile() ?: throw new SandboxError('Unable to create subprocess I/O file');
    }

    /** @param resource $file */
    private static function writeInputFile($file, string $input): void
    {
        $offset = 0;
        while ($offset < strlen($input)) {
            $written = fwrite($file, substr($input, $offset, 65536));
            if ($written === false || $written === 0) {
                throw new SandboxError('Unable to write subprocess input');
            }
            $offset += $written;
        }
        rewind($file);
    }

    /** @param resource $process */
    private static function terminate($process, int $pid, bool $windows): void
    {
        if (!$windows) {
            // The second group kill closes the spawn/setsid race: no helper can spawn
            // another child after SIGKILL, even if its session did not exist on the first try.
            @posix_kill(-$pid, 9);
            @proc_terminate($process, 9);
            @posix_kill(-$pid, 9);
            return;
        }
        if (proc_get_status($process)['running']) {
            $root = getenv('SystemRoot');
            $taskkill = is_string($root) ? $root . '\\System32\\taskkill.exe' : 'taskkill.exe';
            $killer = @proc_open([$taskkill, '/PID', (string) $pid, '/T', '/F'], [
                0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w'],
            ], $unused, options: ['bypass_shell' => true]);
            if (is_resource($killer)) {
                $deadline = self::now() + 1.0;
                while (proc_get_status($killer)['running'] && self::now() < $deadline) {
                    delay(0.005);
                }
                @proc_terminate($killer, 9);
                proc_close($killer);
            }
            @proc_terminate($process, 9);
        }
    }
}
