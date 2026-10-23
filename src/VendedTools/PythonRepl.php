<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\PosixShell;
use Strands\Sandbox\Sandbox;
use Strands\Sandbox\SandboxAbortError;
use Strands\Sandbox\SandboxTimeoutError;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class PythonRepl
{
    public const DEFAULT_NAME = 'python_repl';
    public const DESCRIPTION =
        'Executes Python code and returns output (stdout), error (stderr), and exit_code (non-zero means the '
        . 'code failed). Each call runs in a fresh interpreter; variables, imports, and definitions do not persist '
        . 'across calls. Files written to the working directory persist while the sandbox is alive, so save '
        . 'intermediate results to files when later calls need them. stdin is not available (input() fails). '
        . 'Use print() to surface values.';

    public static function make(
        ?Sandbox $sandbox = null,
        string $name = self::DEFAULT_NAME,
        string $description = self::DESCRIPTION,
        string $language = 'python3',
    ): FunctionTool {
        if ($name === '') {
            throw new \InvalidArgumentException('name must be a non-empty string');
        }
        if (preg_match(PosixShell::LANGUAGE_PATTERN, $language) !== 1) {
            throw new \InvalidArgumentException("language contains invalid characters: {$language}");
        }

        return new FunctionTool($name, $description, [
            'type' => 'object',
            'properties' => [
                'code' => ['type' => 'string', 'description' => 'Python source to execute.'],
                'timeout' => [
                    'type' => 'integer',
                    'default' => 120,
                    'description' => 'Timeout in seconds (default: 120). Must be positive.',
                ],
            ],
            'required' => ['code'],
        ], static function (array $input, ToolContext $context) use ($sandbox, $language): array {
            /** @var array{code: string, timeout?: int} $input */
            $timeout = $input['timeout'] ?? 120;
            if ($timeout <= 0) {
                throw new \InvalidArgumentException("timeout must be a positive number of seconds, got {$timeout}");
            }
            $active = $sandbox ?? $context->agent->sandbox();
            try {
                $result = $active->executeCode($input['code'], $language, new ExecuteOptions(
                    timeout: $timeout,
                    signal: $context->cancellationSignal,
                ));
            } catch (SandboxAbortError $error) {
                throw $error;
            } catch (SandboxTimeoutError $error) {
                throw new SandboxToolTimeoutError($error);
            } catch (\Throwable $error) {
                throw new PythonReplError($error->getMessage(), previous: $error);
            }

            return ['output' => $result->stdout, 'error' => $result->stderr, 'exit_code' => $result->exitCode];
        });
    }
}
