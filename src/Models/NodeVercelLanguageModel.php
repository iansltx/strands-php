<?php

declare(strict_types=1);

namespace Strands\Models;

use Amp\CancelledException;
use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Strands\Agent\CancellationSignal;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ModelException;
use Strands\Runtime\CancellationBridge;
use Strands\Support\Json;

use function Amp\async;
use function Amp\ByteStream\split;

/** Loads an existing LanguageModelV3 export from a trusted Node module. */
final readonly class NodeVercelLanguageModel implements VercelLanguageModel
{
    private string $modulePath;

    public function __construct(
        string $modulePath,
        private string $modelId,
        private string $provider,
        private string $exportName = 'default',
        private string $nodeExecutable = 'node',
    ) {
        $module = realpath($modulePath);
        if ($module === false || !is_file($module)) {
            throw new ConfigurationException('The Vercel provider module must be a local file.');
        }
        if ($modelId === '' || $provider === '' || $exportName === '' || $nodeExecutable === '') {
            throw new ConfigurationException('Vercel model, provider, export and executable names must not be empty.');
        }
        $this->modulePath = $module;
    }

    public function modelId(): string
    {
        return $this->modelId;
    }

    public function provider(): string
    {
        return $this->provider;
    }

    /**
     * @param array<string, mixed> $options
     * @return iterable<array<string, mixed>>
     */
    public function doStream(array $options, ?CancellationSignal $cancellation = null): iterable
    {
        if ($cancellation?->isCancelled()) {
            return;
        }
        $payload = Json::encode([
            'module' => $this->modulePath,
            'exportName' => $this->exportName,
            'modelId' => $this->modelId,
            'provider' => $this->provider,
            'options' => $options,
        ]) . "\n";
        $bridge = $cancellation === null ? null : new CancellationBridge($cancellation);
        $signal = $bridge?->cancellation();
        $process = null;
        try {
            $process = Process::start([$this->nodeExecutable, __DIR__ . '/vercel_worker.mjs'], cancellation: $signal);
            $stderr = $process->getStderr();
            async(static function () use ($stderr): void {
                while ($stderr->read() !== null) {
                    // Provider log messages stay out of the stream protocol.
                }
            })->ignore();
            $process->getStdin()->write($payload);
            $complete = false;
            foreach (split($process->getStdout(), "\n", $signal) as $line) {
                $frame = Json::decodeObject($line);
                $failure = $frame['failure'] ?? null;
                if (is_array($failure)) {
                    /** @var array<string, mixed> $failure */
                    throw VercelStream::failure($failure);
                }
                $part = $frame['part'] ?? null;
                if (is_array($part)) {
                    /** @var array<string, mixed> $part */
                    yield $part;
                }
                $complete = $complete || ($frame['done'] ?? false) === true;
            }
            if ($process->join($signal) !== 0 || !$complete) {
                throw new ModelException('The Vercel provider worker exited before completing its stream. Check the Node executable and module.');
            }
        } catch (CancelledException $exception) {
            if (!$cancellation?->isCancelled()) {
                throw $exception;
            }
        } finally {
            $bridge?->close();
            if ($process !== null) {
                self::close($process);
            }
        }
    }

    private static function close(Process $process): void
    {
        // EOF signals the worker to abort the provider's request.
        $process->getStdin()->close();
        try {
            if ($process->isRunning()) {
                $process->join(new TimeoutCancellation(0.25));
            }
        } catch (CancelledException) {
            $process->kill();
            $process->join();
        } finally {
            $process->getStdout()->close();
            $process->getStderr()->close();
        }
    }
}
