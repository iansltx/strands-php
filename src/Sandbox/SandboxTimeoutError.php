<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final class SandboxTimeoutError extends SandboxError
{
    public function __construct(
        public readonly ?float $seconds,
        public readonly string $stdout = '',
        public readonly string $stderr = '',
    ) {
        parent::__construct("Execution timed out after {$seconds} seconds");
    }
}
