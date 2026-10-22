<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final class SandboxPathNotFoundError extends SandboxError
{
    public function __construct(public readonly string $path)
    {
        parent::__construct("Path not found: {$path}");
    }
}
