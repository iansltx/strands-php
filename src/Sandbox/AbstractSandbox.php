<?php

declare(strict_types=1);

namespace Strands\Sandbox;

abstract class AbstractSandbox implements Sandbox
{
    public function execute(string $command, ?ExecuteOptions $options = null): ExecutionResult
    {
        foreach ($this->executeStreaming($command, $options) as $event) {
            if ($event instanceof ExecutionResult) {
                return $event;
            }
        }

        throw new SandboxError('executeStreaming() did not yield an ExecutionResult');
    }

    public function executeCode(string $code, string $language, ?ExecuteOptions $options = null): ExecutionResult
    {
        foreach ($this->executeCodeStreaming($code, $language, $options) as $event) {
            if ($event instanceof ExecutionResult) {
                return $event;
            }
        }

        throw new SandboxError('executeCodeStreaming() did not yield an ExecutionResult');
    }

    /** Text is UTF-8 by convention; use readFile() for arbitrary encodings. */
    public function readText(string $path): string
    {
        return $this->readFile($path);
    }

    public function writeText(string $path, string $content): void
    {
        $this->writeFile($path, $content);
    }

    public function getTools(): array
    {
        return [];
    }
}
