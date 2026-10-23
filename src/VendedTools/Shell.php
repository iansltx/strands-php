<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\Sandbox;
use Strands\Sandbox\SandboxAbortError;
use Strands\Sandbox\SandboxTimeoutError;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class Shell
{
    public const DEFAULT_NAME = 'shell';
    public const DESCRIPTION =
        'Executes shell commands and returns output (stdout), error (stderr), and exit_code (non-zero means the '
        . 'command failed). Each call runs in a fresh shell; '
        . 'state such as variables and the working directory does not persist across calls.';

    public static function make(
        ?Sandbox $sandbox = null,
        string $name = self::DEFAULT_NAME,
        string $description = self::DESCRIPTION,
    ): FunctionTool {
        return new FunctionTool($name, $description, [
            'type' => 'object',
            'properties' => [
                'command' => ['type' => 'string', 'description' => 'The shell command to execute.'],
                'timeout' => [
                    'type' => 'integer',
                    'default' => 120,
                    'description' => 'Timeout in seconds (default: 120).',
                ],
            ],
            'required' => ['command'],
        ], static function (array $input, ToolContext $context) use ($sandbox): array {
            /** @var array{command: string, timeout?: int} $input */
            $active = $sandbox ?? $context->agent->sandbox();
            try {
                $result = $active->execute($input['command'], new ExecuteOptions(
                    timeout: $input['timeout'] ?? 120,
                    signal: $context->cancellationSignal,
                ));
            } catch (SandboxAbortError $error) {
                throw $error;
            } catch (SandboxTimeoutError $error) {
                throw new SandboxToolTimeoutError($error);
            } catch (\Throwable $error) {
                throw new ShellExecutionError($error->getMessage(), previous: $error);
            }

            return ['output' => $result->stdout, 'error' => $result->stderr, 'exit_code' => $result->exitCode];
        });
    }
}
