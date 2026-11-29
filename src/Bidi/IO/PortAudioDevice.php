<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredFuture;
use Amp\Process\Process;
use Amp\Sync\LocalMutex;
use Amp\TimeoutCancellation;
use Strands\Bidi\Models\AudioConfiguration;
use Strands\Runtime\JsonProcess;
use Strands\Support\Json;

use function Amp\async;
use function Amp\ByteStream\splitLines;

/** Uses PyAudio in a local worker so native callbacks never block the PHP event loop. */
final class PortAudioDevice implements AudioDevice
{
    private ?Process $process = null;
    private ?\Throwable $failure = null;
    private readonly LocalMutex $lifecycle;
    private readonly LocalMutex $writes;
    private int $nextId = 0;
    private int $captureLimit = 100;
    private int $captureGeneration = 0;
    private ?int $captureStream = null;

    /** @var array<string, true> */
    private array $active = [];

    /** @var \SplQueue<string> */
    private readonly \SplQueue $frames;

    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $frameReady = null;

    /** @var array<int, DeferredFuture<array<string, mixed>>> */
    private array $pending = [];

    public function __construct(private readonly ?string $python = null)
    {
        $this->lifecycle = new LocalMutex();
        $this->writes = new LocalMutex();
        $this->frames = new \SplQueue();
    }

    public function start(AudioDirection $direction, AudioConfiguration $formats, AudioIOConfig $config): void
    {
        $lock = $this->lifecycle->acquire();
        try {
            if (isset($this->active[$direction->value])) {
                throw new \LogicException('The requested PortAudio stream is already running.');
            }
            $config->validate($formats, $direction);
            $deadline = new TimeoutCancellation(5);
            if ($this->process === null) {
                $this->launch($deadline);
            }
            if ($direction === AudioDirection::Input) {
                $this->clearCapture();
                $this->captureStream = ++$this->captureGeneration;
                $this->captureLimit = $config->inputBufferSize ?? 100;
            }
            $format = $direction === AudioDirection::Input ? $formats->input : $formats->output;
            $echo = $config->audioProcessor?->echoCancellation === true;
            $frames = $direction === AudioDirection::Input ? $config->inputFramesPerBuffer : $config->outputFramesPerBuffer;
            $this->command('open', [
                'direction' => $direction->value,
                'captureStream' => $this->captureStream,
                'rate' => $format->sampleRate,
                'channels' => $format->channels,
                'index' => $direction === AudioDirection::Input ? $config->inputDeviceIndex : $config->outputDeviceIndex,
                'frames' => $echo ? max(1, intdiv($format->sampleRate, 100)) : ($frames ?? 512),
                'bufferSize' => $direction === AudioDirection::Input ? $this->captureLimit : ($config->outputBufferSize ?? 0),
                'outputRate' => $formats->output->sampleRate,
                'processor' => $config->audioProcessor === null ? null : [
                    'echoCancellation' => $echo,
                    'streamDelayMs' => $config->audioProcessor->streamDelayMilliseconds,
                ],
            ], $deadline);
            $this->active[$direction->value] = true;
        } catch (\Throwable $error) {
            if ($direction === AudioDirection::Input && !isset($this->active[$direction->value])) {
                $this->captureStream = null;
                $this->clearCapture();
            }
            if ($this->active === [] || $error instanceof CancelledException) {
                $this->shutdown();
            }
            throw $error;
        } finally {
            $lock->release();
        }
    }

    public function capture(Cancellation $cancellation): ?string
    {
        while (isset($this->active[AudioDirection::Input->value])) {
            $cancellation->throwIfRequested();
            if ($this->failure !== null) {
                throw $this->failure;
            }
            if (!$this->frames->isEmpty()) {
                return $this->frames->dequeue();
            }
            ($this->frameReady ??= new DeferredFuture())->getFuture()->await($cancellation);
        }

        return null;
    }

    public function play(string $pcm, Cancellation $cancellation): void
    {
        $this->assertOutput();
        $this->command('play', ['pcm' => base64_encode($pcm)], new CompositeCancellation($cancellation, new TimeoutCancellation(5)));
    }

    public function clearPlayback(Cancellation $cancellation): void
    {
        $this->assertOutput();
        $this->command('clear', [], new CompositeCancellation($cancellation, new TimeoutCancellation(5)));
    }

    public function stop(AudioDirection $direction): void
    {
        $lock = $this->lifecycle->acquire();
        try {
            if (!isset($this->active[$direction->value])) {
                return;
            }
            unset($this->active[$direction->value]);
            if ($direction === AudioDirection::Input) {
                $this->captureStream = null;
                $this->clearCapture();
            }
            try {
                if ($this->failure === null && $this->process !== null) {
                    $this->command('close', ['direction' => $direction->value], new TimeoutCancellation(1));
                }
            } catch (\Throwable $error) {
                $this->shutdown();
                throw $error;
            } finally {
                if ($this->active === []) {
                    $this->shutdown();
                }
            }
        } finally {
            $lock->release();
        }
    }

    public function __destruct()
    {
        $this->shutdown();
    }

    private function assertOutput(): void
    {
        if (!isset($this->active[AudioDirection::Output->value])) {
            throw new \LogicException('Start PortAudio playback before writing.');
        }
    }

    private function launch(Cancellation $cancellation): void
    {
        $python = $this->python ?? (getenv('STRANDS_AUDIO_PYTHON') ?: 'python3');
        $worker = Process::start([$python, '-I', '-u', __DIR__ . '/portaudio_worker.py'], environment: JsonProcess::environment(), cancellation: $cancellation);
        $this->process = $worker;
        $this->failure = null;
        $owner = \WeakReference::create($this);
        $stderr = $worker->getStderr();
        $stderr->unreference();
        async(static function () use ($stderr): void {
            while ($stderr->read() !== null) {
                // PortAudio may print diagnostics. Command failures are also sent on stdout.
            }
        })->ignore();
        async(static function () use ($owner, $worker): void {
            $failure = new \RuntimeException('The PortAudio worker closed its output.');
            try {
                foreach (splitLines($worker->getStdout()) as $line) {
                    $device = $owner->get();
                    if ($device === null || $device->process !== $worker) {
                        return;
                    }
                    $device->receive(Json::decodeObject($line));
                    unset($device);
                }
            } catch (\Throwable $error) {
                $failure = new \RuntimeException('The PortAudio worker failed.', previous: $error);
            } finally {
                $device = $owner->get();
                if ($device !== null && $device->process === $worker) {
                    $device->fail($failure);
                }
            }
        })->ignore();
    }

    /** @param array<string, mixed> $params */
    private function command(string $operation, array $params, Cancellation $cancellation): void
    {
        $worker = $this->process ?? throw new \LogicException('PortAudio is inactive.');
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $id = ++$this->nextId;
        $reply = $this->pending[$id] = new DeferredFuture();
        try {
            $frame = Json::encode(['id' => $id, 'operation' => $operation, ...$params]) . "\n";
            $lock = $this->writes->acquire();
            try {
                $cancellation->throwIfRequested();
                $this->assertWorker($worker);
                $written = async(static fn () => $worker->getStdin()->write($frame));
                try {
                    $written->await($cancellation);
                } catch (\Throwable $error) {
                    $written->ignore();
                    $this->fail(new \RuntimeException('Unable to send a complete command to PortAudio.', previous: $error));
                    $worker->kill();
                    throw $error;
                }
            } finally {
                $lock->release();
            }
            $answer = $reply->getFuture()->await($cancellation);
            if (($answer['success'] ?? null) !== true) {
                $error = $answer['error'] ?? null;
                throw new \RuntimeException(is_string($error) ? $error : 'PortAudio rejected a worker command.');
            }
        } finally {
            unset($this->pending[$id]);
        }
    }

    /** @param array<string, mixed> $message */
    private function receive(array $message): void
    {
        $type = $message['type'] ?? null;
        if ($type === 'input' || $type === 'error') {
            if ($this->captureStream === null || ($message['stream'] ?? null) !== $this->captureStream) {
                return;
            }
        }
        if ($type === 'input') {
            $base64 = $message['pcm'] ?? null;
            $bytes = is_string($base64) ? base64_decode($base64, true) : false;
            if ($bytes === false) {
                throw new \UnexpectedValueException('PortAudio sent invalid PCM data.');
            }
            if ($this->frames->count() >= $this->captureLimit) {
                $this->frames->dequeue();
            }
            $this->frames->enqueue($bytes);
            $this->wakeCapture();
        } elseif ($type === 'error') {
            $error = $message['error'] ?? null;
            $this->fail(new \RuntimeException(is_string($error) ? $error : 'A PortAudio callback failed.'));
        } else {
            $id = $message['id'] ?? null;
            $reply = is_int($id) ? ($this->pending[$id] ?? null) : null;
            if ($reply !== null && !$reply->isComplete()) {
                $reply->complete($message);
            }
        }
    }

    private function assertWorker(Process $worker): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->process !== $worker) {
            throw new \RuntimeException('The PortAudio worker was replaced.');
        }
    }

    private function fail(\Throwable $error): void
    {
        $this->failure ??= $error;
        foreach ($this->pending as $waiting) {
            if (!$waiting->isComplete()) {
                $waiting->getFuture()->ignore();
                $waiting->error($error);
            }
        }
        $this->wakeCapture();
    }

    private function wakeCapture(): void
    {
        $ready = $this->frameReady;
        $this->frameReady = null;
        $ready?->complete();
    }

    private function clearCapture(): void
    {
        while (!$this->frames->isEmpty()) {
            $this->frames->dequeue();
        }
        $this->wakeCapture();
    }

    private function shutdown(): void
    {
        $worker = $this->process;
        $this->process = null;
        $this->fail(new \RuntimeException('The PortAudio device was closed.'));
        $this->clearCapture();
        if ($worker !== null) {
            $worker->getStdin()->close();
            try {
                $worker->join(new TimeoutCancellation(0.5));
            } catch (\Throwable) {
                $worker->kill();
            } finally {
                $worker->getStdout()->close();
                $worker->getStderr()->close();
            }
        }
    }
}
