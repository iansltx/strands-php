<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final class SandboxIsADirectoryError extends SandboxError
{
    public function __construct(public readonly string $path)
    {
        parent::__construct("Path is a directory: {$path}");
    }
}
