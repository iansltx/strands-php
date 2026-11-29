<?php

declare(strict_types=1);

namespace Strands\VendedInterventions\Dogwood;

use Amp\Process\Process;
use Amp\Sync\LocalMutex;
use Amp\TimeoutCancellation;
use Strands\Runtime\JsonProcess;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

use function Amp\async;

/** Keeps one Dogwood authorizer, including its temporal history, alive per handler. */
final class DogwoodPythonEngine implements DogwoodEngine
{
    private const int MAX_FRAME = 16 * 1024 * 1024;

    private ?Process $process = null;
    private readonly LocalMutex $mutex;
    private string $buffer = '';

    public function __construct(private readonly ?string $python = null)
    {
        $this->mutex = new LocalMutex();
    }

    public function initialize(string $policies, ?string $schema, array $tools, array $entities, ?string $namespace, bool $enrich): array
    {
        if ($this->process !== null) {
            throw new \LogicException('This Dogwood engine already belongs to a handler.');
        }
        $python = $this->python ?? (getenv('STRANDS_DOGWOOD_PYTHON') ?: 'python3');
        $this->process = Process::start([$python, '-I', '-u', __DIR__ . '/dogwood_worker.py'], environment: JsonProcess::environment());
        $stderr = $this->process->getStderr();
        $stderr->unreference();
        async(static function () use ($stderr): void {
            while ($stderr->read() !== null) {
                // The worker reports its errors on the JSON channel.
            }
        })->ignore();
        try {
            $response = $this->query([
                'operation' => 'initialize', 'policies' => $policies, 'schema' => $schema, 'namespace' => $namespace,
                'entities' => array_map(self::entity(...), $entities), 'enrich' => $enrich,
                'tools' => array_map(static fn (ToolSpec $tool): array => $tool->toArray(), $tools),
            ]);
            $type = $response['principalType'] ?? null;
            if (!is_string($type) || $type === '') {
                throw new \RuntimeException('The Dogwood worker returned an invalid principal type.');
            }

            return [
                'principalType' => $type, 'actions' => self::names($response['actions'] ?? null),
                'enrichedActions' => self::names($response['enrichedActions'] ?? null),
            ];
        } catch (\Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    public function decide(string $tool, array $principal, array $input, ?array $session): ?string
    {
        $response = $this->query([
            'operation' => 'request', 'tool' => $tool, 'principal' => $principal, 'input' => (object) $input,
            'session' => $session === null ? null : (object) $session,
        ]);
        if (($response['allowed'] ?? null) === true) {
            return null;
        }
        $reason = $response['denial'] ?? null;

        return is_string($reason) && $reason !== '' ? $reason : 'The Dogwood engine returned no authorization decision.';
    }

    public function record(string $tool, array $principal, array $input, bool $succeeded): void
    {
        $this->query([
            'operation' => $succeeded ? 'response' : 'error', 'tool' => $tool, 'principal' => $principal, 'input' => (object) $input,
        ]);
    }

    public function reset(): void
    {
        $this->query(['operation' => 'reset']);
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @param array<string, mixed> $entity
     * @return array<string, mixed>
     */
    private static function entity(array $entity): array
    {
        if (($entity['attrs'] ?? null) === []) {
            $entity['attrs'] = new \stdClass();
        }

        return $entity;
    }

    /** @return list<string> */
    private static function names(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || !array_all($value, static fn (mixed $item): bool => is_string($item))) {
            throw new \RuntimeException('The Dogwood worker returned invalid action metadata.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function query(array $request): array
    {
        $json = Json::encode($request);
        if (strlen($json) > self::MAX_FRAME) {
            throw new \RuntimeException('The Dogwood request exceeds the frame size limit.');
        }
        $lock = $this->mutex->acquire();
        $deadline = new TimeoutCancellation(10.0);
        try {
            $process = $this->process;
            if ($process === null || !$process->isRunning()) {
                throw new \RuntimeException('The Dogwood authorization worker is unavailable.');
            }
            $process->getStdin()->write($json . "\n");
            $stdout = $process->getStdout();
            while (($newline = strpos($this->buffer, "\n")) === false) {
                if (strlen($this->buffer) > self::MAX_FRAME) {
                    throw new \RuntimeException('The Dogwood worker response exceeds the frame size limit.');
                }
                $chunk = $stdout->read($deadline, 65536);
                if ($chunk === null) {
                    throw new \RuntimeException('The Dogwood worker did not return a complete response.');
                }
                $this->buffer .= $chunk;
            }
            if ($newline > self::MAX_FRAME) {
                throw new \RuntimeException('The Dogwood worker response exceeds the frame size limit.');
            }
            $result = Json::decodeObject(substr($this->buffer, 0, $newline));
            $this->buffer = substr($this->buffer, $newline + 1);
        } catch (\Throwable $error) {
            $this->close();
            throw $error;
        } finally {
            $lock->release();
        }
        if (($result['ok'] ?? null) !== true) {
            $message = $result['error'] ?? null;
            throw new \RuntimeException(is_string($message) ? $message : 'The Dogwood engine failed.');
        }

        return $result;
    }

    private function close(): void
    {
        $process = $this->process;
        $this->process = null;
        if ($process === null) {
            return;
        }
        $process->getStdin()->close();
        $process->getStdout()->close();
        $process->getStderr()->close();
        $process->kill();
    }
}
