<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final readonly class ExecutionResult
{
    /** @param list<OutputFile> $outputFiles */
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public array $outputFiles = [],
    ) {
    }

    public function type(): string
    {
        return 'executionResult';
    }
}
