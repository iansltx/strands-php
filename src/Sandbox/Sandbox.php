<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Generator;
use Strands\Tools\Tool;

/** An execution environment, not necessarily a security boundary. */
interface Sandbox
{
    /** @return Generator<int, StreamChunk|ExecutionResult, mixed, void> */
    public function executeStreaming(string $command, ?ExecuteOptions $options = null): Generator;

    /** @return Generator<int, StreamChunk|ExecutionResult, mixed, void> */
    public function executeCodeStreaming(string $code, string $language, ?ExecuteOptions $options = null): Generator;

    public function execute(string $command, ?ExecuteOptions $options = null): ExecutionResult;

    public function executeCode(string $code, string $language, ?ExecuteOptions $options = null): ExecutionResult;

    /** Read raw bytes; PHP strings are binary-safe. */
    public function readFile(string $path): string;

    /** Write raw bytes, creating parent directories as necessary. */
    public function writeFile(string $path, string $content): void;

    public function removeFile(string $path): void;

    /** @return list<FileInfo> */
    public function listFiles(string $path): array;

    public function readText(string $path): string;

    public function writeText(string $path, string $content): void;

    /** @return list<Tool> */
    public function getTools(): array;
}
