<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final class SandboxPermissionError extends SandboxError
{
    public function __construct(public readonly string $path)
    {
        parent::__construct("Permission denied: {$path}");
    }
}
