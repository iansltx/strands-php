<?php

declare(strict_types=1);

namespace Strands\Runtime;

use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Strands\Support\Json;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\Future\await;

/** @internal One request to a trusted local worker with a fixed executable and script. */
final class JsonProcess
{
    private const int LIMIT = 16 * 1024 * 1024;

    /**
     * @param non-empty-list<string> $command
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function call(array $command, array $request, float $timeout = 10.0): array
    {
        $payload = Json::encode($request);
        if (strlen($payload) > self::LIMIT) {
            throw new \RuntimeException('The worker request exceeds the size limit.');
        }
        $deadline = new TimeoutCancellation($timeout);
        $process = Process::start($command, environment: self::environment(), cancellation: $deadline);
        $stdin = $process->getStdin();
        try {
            $output = async(static fn (): string => buffer($process->getStdout(), $deadline, self::LIMIT));
            $errors = async(static fn (): string => buffer($process->getStderr(), $deadline, 8192));
            $stdin->write($payload);
            $stdin->close();
            [$stdout, $stderr] = await([$output, $errors], $deadline);
            if ($process->join($deadline) !== 0) {
                throw new \RuntimeException('The worker exited with an error.' . ($stderr === '' ? '' : ' ' . trim($stderr)));
            }

            return Json::decodeObject($stdout);
        } finally {
            $stdin->close();
            $process->getStdout()->close();
            $process->getStderr()->close();
            if ($process->isRunning()) {
                $process->kill();
                $process->join();
            }
        }
    }

    /** @return array<string, string> */
    public static function environment(): array
    {
        $environment = [];
        foreach (['PATH', 'SystemRoot', 'TMPDIR', 'TMP', 'TEMP', 'LANG', 'LC_ALL'] as $name) {
            $value = getenv($name);
            if (is_string($value)) {
                $environment[$name] = $value;
            }
        }

        return $environment;
    }
}
