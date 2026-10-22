<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final class SandboxAbortError extends SandboxError
{
    public function __construct()
    {
        parent::__construct('Execution aborted');
    }
}
