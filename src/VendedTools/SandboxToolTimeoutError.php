<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\Sandbox\SandboxError;
use Strands\Sandbox\SandboxTimeoutError;

/** Preserves the final sandbox timeout's cause while making partial output visible to the model. */
final class SandboxToolTimeoutError extends SandboxError
{
    /** @var array{output: string, error: string, exit_code: int} */
    public readonly array $partial;
    public readonly ?float $seconds;
    public readonly string $stdout;
    public readonly string $stderr;

    public function __construct(SandboxTimeoutError $previous)
    {
        $this->seconds = $previous->seconds;
        $this->stdout = $previous->stdout;
        $this->stderr = $previous->stderr;
        $this->partial = ['output' => $this->stdout, 'error' => $this->stderr, 'exit_code' => 124];
        parent::__construct(
            $previous->getMessage() . "\n" . json_encode($this->partial, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            previous: $previous,
        );
    }
}
