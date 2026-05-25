<?php

declare(strict_types=1);

namespace Strands\Tools;

final class ToolWatcher
{
    /** @var list<string> */
    private array $directories;

    /** @var list<string> */
    private array $extensions;

    /** @var array<string, string> */
    private array $snapshot = [];

    private bool $running = false;

    /**
     * @param list<string>|null $directories
     * @param list<string> $extensions
     * @param callable(string, string, ToolRegistry): void|null $onChange
     */
    public function __construct(
        private ToolRegistry $toolRegistry,
        ?array $directories = null,
        array $extensions = ["php"],
        private int $pollIntervalMilliseconds = 1_000,
        private mixed $onChange = null,
    ) {
        $this->directories =
            $directories ?? $toolRegistry->getToolDirectories();
        $this->extensions = array_values(
            array_map(
                static fn(string $extension): string => ltrim($extension, "."),
                $extensions,
            ),
        );
        $this->snapshot = $this->scan();
    }

    /** @return list<string> */
    public function directories(): array
    {
        return $this->directories;
    }

    /** @return array<string, string> */
    public function snapshot(): array
    {
        return $this->snapshot;
    }

    /**
     * Poll once for modified, new, or removed tool files.
     *
     * @return list<string> Changed tool names.
     */
    public function poll(): array
    {
        $current = $this->scan();
        $changedFiles = [];

        foreach ($current as $path => $fingerprint) {
            if (
                !array_key_exists($path, $this->snapshot) ||
                $this->snapshot[$path] !== $fingerprint
            ) {
                $changedFiles[] = $path;
            }
        }

        foreach ($this->snapshot as $path => $_modifiedTime) {
            if (!array_key_exists($path, $current)) {
                $changedFiles[] = $path;
            }
        }

        $this->snapshot = $current;
        $changedToolNames = [];
        foreach (array_values(array_unique($changedFiles)) as $path) {
            $toolName = pathinfo($path, PATHINFO_FILENAME);
            if ($toolName === "" || str_starts_with($toolName, "__")) {
                continue;
            }

            $changedToolNames[] = $toolName;
            if (is_callable($this->onChange)) {
                ($this->onChange)($toolName, $path, $this->toolRegistry);
                continue;
            }

            if (is_file($path)) {
                $this->toolRegistry->reloadTool($toolName, $path);
            } else {
                $this->toolRegistry->remove($toolName);
            }
        }

        return array_values(array_unique($changedToolNames));
    }

    public function start(?int $maxIterations = null): void
    {
        $this->running = true;
        $iterations = 0;
        while ($this->running) {
            $this->poll();
            ++$iterations;

            if ($maxIterations !== null && $iterations >= $maxIterations) {
                break;
            }

            usleep(max(0, $this->pollIntervalMilliseconds) * 1_000);
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /** @return array<string, string> */
    private function scan(): array
    {
        $snapshot = [];
        foreach ($this->directories as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            foreach ($this->extensions as $extension) {
                $pattern =
                    rtrim($directory, DIRECTORY_SEPARATOR) .
                    DIRECTORY_SEPARATOR .
                    "*." .
                    $extension;
                $paths = glob($pattern) ?: [];
                foreach ($paths as $path) {
                    if (
                        !is_file($path) ||
                        str_starts_with(basename($path), "__")
                    ) {
                        continue;
                    }

                    $realPath = realpath($path) ?: $path;
                    $snapshot[$realPath] = $this->fingerprint($path);
                }
            }
        }

        ksort($snapshot);

        return $snapshot;
    }

    private function fingerprint(string $path): string
    {
        clearstatcache(false, $path);

        return implode(":", [
            (string) filemtime($path),
            (string) filesize($path),
            (string) sha1_file($path),
        ]);
    }
}
