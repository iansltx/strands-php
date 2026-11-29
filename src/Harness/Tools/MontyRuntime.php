<?php

declare(strict_types=1);

namespace Strands\Harness\Tools;

use Amp\ByteStream\ReadableResourceStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\Process\Process;
use Amp\Sync\LocalMutex;
use Revolt\EventLoop;
use Strands\Exceptions\ToolException;
use Strands\Runtime\AggregateException;
use Strands\Runtime\StopAll;
use Strands\Runtime\TaskPool;
use Strands\Support\Json;

/** Runs the pinned Monty interpreter in a child process and brokers its tool requests. */
final readonly class MontyRuntime implements ProgrammaticRuntime
{
    private const int FRAME_BYTES = 16 * 1024 * 1024;
    private const int DIAGNOSTIC_BYTES = 8_192;

    public function __construct(private ?string $python = null)
    {
    }

    public function run(string $code, array $externalTools, \Closure $invokeTool, ?Cancellation $cancellation = null): string
    {
        $input = self::encode(['type' => 'run', 'code' => $code, 'tools' => $externalTools]);
        $python = $this->python ?? (getenv('STRANDS_MONTY_PYTHON') ?: 'python3');
        $process = Process::start([$python, '-I', '-u', __DIR__ . '/monty_worker.py'], environment: self::environment(), cancellation: $cancellation);
        $stdin = $process->getStdin();
        $stdout = $process->getStdout();
        $writeLock = new LocalMutex();
        $pool = new TaskPool(11, 64, cancelOnFailure: true);
        $shutdown = new DeferredCancellation();
        $scopes = [$pool->cancellation(), $shutdown->getCancellation()];
        if ($cancellation !== null) {
            $scopes[] = $cancellation;
        }
        $token = new CompositeCancellation(...$scopes);
        $diagnostics = '';
        $failure = null;
        try {
            $pool->spawn(static function () use ($process, $token, &$diagnostics): void {
                $errorStream = $process->getStderr();
                while (($chunk = $errorStream->read($token)) !== null) {
                    $room = self::DIAGNOSTIC_BYTES - strlen($diagnostics);
                    if ($room > 0) {
                        $diagnostics .= substr($chunk, 0, $room);
                    }
                }
            });
            $stdin->write($input);
            $buffer = '';
            $bound = array_fill_keys($externalTools, true);
            $seen = [];
            while (($frame = self::readFrame($stdout, $buffer, $token)) !== null) {
                $type = $frame['type'] ?? null;
                if ($type === 'result' && is_string($frame['text'] ?? null) && is_bool($frame['ok'] ?? null)) {
                    if (!$frame['ok']) {
                        throw new ToolException($frame['text']);
                    }

                    return $frame['text'];
                }
                $id = $frame['id'] ?? null;
                $name = $frame['tool'] ?? null;
                $args = $frame['args'] ?? null;
                if (
                    $type !== 'tool_call' || !is_int($id) || $id < 1 || isset($seen[$id]) || !is_string($name) || !isset($bound[$name])
                    || !is_array($args) || ($args !== [] && array_is_list($args))
                ) {
                    throw new ToolException('The Monty worker sent an invalid tool request.');
                }
                $seen[$id] = true;
                $pool->spawn(static function () use ($name, $args, $id, $invokeTool, $writeLock, $stdin, $token): void {
                    try {
                        $reply = self::encode(['type' => 'tool_result', 'id' => $id, 'ok' => true, 'value' => $invokeTool($name, $args, $token)]);
                    } catch (\Throwable $error) {
                        $reply = self::encode(['type' => 'tool_result', 'id' => $id, 'ok' => false,
                            'error' => substr($error->getMessage(), 0, self::DIAGNOSTIC_BYTES)]);
                    }
                    $lock = $writeLock->acquire();
                    try {
                        if (!$token->isRequested()) {
                            $stdin->write($reply);
                        }
                    } catch (\Throwable $error) {
                        if (!$token->isRequested()) {
                            throw $error;
                        }
                    } finally {
                        $lock->release();
                    }
                });
            }
            throw new ToolException('The Monty worker exited without a result.' . ($diagnostics === '' ? '' : ' ' . trim($diagnostics)));
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            $shutdown->cancel();
            try {
                StopAll::run([$stdin->close(...), $pool->close(...), static fn () => self::reap($process)]);
            } catch (\Throwable $error) {
                AggregateException::throwIfAny($failure === null ? [$error] : [$failure, $error]);
            }
        }
    }

    /** @return array<string, mixed>|null */
    private static function readFrame(ReadableResourceStream $stream, string &$buffer, Cancellation $cancellation): ?array
    {
        while (($newline = strpos($buffer, "\n")) === false) {
            if (strlen($buffer) > self::FRAME_BYTES) {
                throw new ToolException('The Monty worker sent an oversized frame.');
            }
            $chunk = $stream->read($cancellation, 65_536);
            if ($chunk === null) {
                if ($buffer !== '') {
                    throw new ToolException('The Monty worker closed with a partial frame.');
                }
                return null;
            }
            $buffer .= $chunk;
        }
        if ($newline > self::FRAME_BYTES) {
            throw new ToolException('The Monty worker sent an oversized frame.');
        }
        $line = substr($buffer, 0, $newline);
        $buffer = substr($buffer, $newline + 1);

        return Json::decodeObject($line);
    }

    /** @param array<string, mixed> $frame */
    private static function encode(array $frame): string
    {
        $json = Json::encode($frame);
        if (strlen($json) > self::FRAME_BYTES) {
            throw new ToolException('The Monty request or tool result exceeds the frame size limit.');
        }

        return $json . "\n";
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        $environment = ['PYTHONIOENCODING' => 'utf-8'];
        foreach (['PATH', 'SystemRoot', 'TMPDIR', 'TMP', 'TEMP', 'LANG', 'LC_ALL'] as $name) {
            $value = getenv($name);
            if (is_string($value)) {
                $environment[$name] = $value;
            }
        }

        return $environment;
    }

    private static function reap(Process $process): void
    {
        $deadline = new DeferredCancellation();
        $timer = EventLoop::delay(1, static fn () => $deadline->cancel());
        try {
            $process->join($deadline->getCancellation());
        } catch (CancelledException) {
            $process->kill();
            $process->join();
        } finally {
            EventLoop::cancel($timer);
            $process->getStdout()->close();
            $process->getStderr()->close();
        }
    }
}
