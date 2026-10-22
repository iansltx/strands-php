<?php

declare(strict_types=1);

namespace Strands\Storage;

use Strands\Sandbox\Sandbox;
use Strands\Sandbox\SandboxPathNotFoundError;
use Strands\Storage\Search\KeywordSearchStrategy;
use Strands\Storage\Search\SearchStrategy;

final class LocalFileStorage extends AbstractStorage implements ScopedStorage
{
    public readonly string $baseDirectory;

    public function __construct(
        string $baseDirectory,
        SearchStrategy $searchStrategy = new KeywordSearchStrategy(),
        private readonly ?Sandbox $sandbox = null,
    ) {
        parent::__construct($searchStrategy);
        if ($sandbox !== null) {
            if (self::requiresHostFilesystem($searchStrategy)) {
                throw new \InvalidArgumentException(
                    $searchStrategy::class . ' requires host filesystem access and cannot be used with a sandbox.',
                );
            }
            $directory = rtrim(preg_replace('~/+~', '/', $baseDirectory) ?? $baseDirectory, '/');
            $this->baseDirectory = $directory === '' ? '/' : $directory;
            return;
        }
        if (is_link($baseDirectory)) {
            throw new StorageError('Storage base directory must not be a symlink.');
        }
        if (!is_dir($baseDirectory) && !@mkdir($baseDirectory, 0700, true) && !is_dir($baseDirectory)) {
            throw new StorageError('Unable to create storage directory.');
        }
        $directory = realpath($baseDirectory);
        if ($directory === false) {
            throw new StorageError('Unable to resolve storage directory.');
        }
        $this->baseDirectory = $directory;
    }

    public function write(string $key, string $data): void
    {
        $key = StorageKey::normalize($key);
        $path = $this->path($key);
        if ($this->sandbox !== null) {
            try {
                $this->sandbox->writeFile($path, $data);
            } catch (\Throwable $error) {
                throw new StorageError("Failed to write '{$key}' to sandbox storage.", 0, $error);
            }
            return;
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new StorageError('Unable to create storage parent directory.');
        }
        $this->path($key);
        $temporary = tempnam($directory, '.strands-');
        if ($temporary === false) {
            throw new StorageError('Unable to create temporary storage file.');
        }
        try {
            if (file_put_contents($temporary, $data, LOCK_EX) === false || !rename($temporary, $path)) {
                throw new StorageError('Unable to write storage file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        $this->searchStrategy->index($this, $key, $data);
    }

    public function read(string $key): ?string
    {
        $path = $this->path(StorageKey::normalize($key));
        if ($this->sandbox !== null) {
            try {
                return $this->sandbox->readFile($path);
            } catch (SandboxPathNotFoundError) {
                return null;
            } catch (\Throwable $error) {
                throw new StorageError("Failed to read '{$key}' from sandbox storage.", 0, $error);
            }
        }
        if (!is_file($path)) {
            return null;
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new StorageError('Unable to read storage file.');
        }

        return $data;
    }

    public function delete(string $key): void
    {
        $path = $this->path(StorageKey::normalize($key));
        if ($this->sandbox !== null) {
            try {
                $this->sandbox->removeFile($path);
            } catch (SandboxPathNotFoundError) {
                return;
            } catch (\Throwable $error) {
                throw new StorageError("Failed to delete '{$key}' from sandbox storage.", 0, $error);
            }
            return;
        }
        if (is_file($path) && !unlink($path)) {
            throw new StorageError('Unable to delete storage file.');
        }
    }

    /** @return list<string> */
    public function list(string $query = ''): array
    {
        $prefix = StorageKey::prefix($query);
        if ($this->sandbox !== null) {
            try {
                $keys = array_values(array_filter(
                    $this->listSandbox($this->baseDirectory),
                    static fn(string $key): bool => str_starts_with($key, $prefix),
                ));
            } catch (\Throwable $error) {
                throw new StorageError('Failed to list sandbox storage.', 0, $error);
            }
            sort($keys, SORT_STRING);

            return $keys;
        }
        $this->assertBaseDirectory();
        $keys = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $this->baseDirectory,
            \FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo || !$entry->isFile() || $entry->isLink()) {
                continue;
            }
            $key = substr($entry->getPathname(), strlen($this->baseDirectory) + 1);
            if (str_starts_with($key, $prefix) && !self::isInternal(basename($key))) {
                $keys[] = $key;
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    public function scopedBackend(string $prefix): self
    {
        $prefix = rtrim(StorageKey::prefix($prefix), '/');
        if ($this->sandbox === null) {
            $this->assertBaseDirectory();
        }
        $directory = $prefix === '' ? $this->baseDirectory : $this->path($prefix);

        return new self($directory, $this->searchStrategy, $this->sandbox);
    }

    /** Null when I/O is sandboxed: host indexes must never use sandbox paths. */
    public function localDirectory(): ?string
    {
        if ($this->sandbox !== null) {
            return null;
        }
        $this->assertBaseDirectory();

        return $this->baseDirectory;
    }

    public function forSandbox(Sandbox $sandbox): self
    {
        if ($this->sandbox === $sandbox) {
            return $this;
        }
        $strategy = $this->searchStrategy;
        if (self::requiresHostFilesystem($strategy)) {
            trigger_error(
                $strategy::class . ' requires host filesystem access and is not compatible with sandboxed storage '
                . '— dropping search strategy, falling back to keyword search.',
                E_USER_WARNING,
            );
            $strategy = new KeywordSearchStrategy();
        }

        return new self($this->baseDirectory, $strategy, $sandbox);
    }

    private function path(string $key): string
    {
        if ($this->sandbox !== null) {
            return rtrim($this->baseDirectory, '/') . '/' . $key;
        }
        $this->assertBaseDirectory();
        $path = $this->baseDirectory;
        foreach (explode('/', $key) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) {
                throw new StorageError('Storage paths must not follow symlinks.');
            }
        }

        return $path;
    }

    private function assertBaseDirectory(): void
    {
        // A scoped backend must also detect replacement of its parent namespace/root.
        $directory = $this->baseDirectory;
        while (true) {
            clearstatcache(true, $directory);
            if (is_link($directory)) {
                throw new StorageError('Storage base directory and ancestors must not be replaced by symlinks.');
            }
            $parent = dirname($directory);
            if ($parent === $directory) {
                return;
            }
            $directory = $parent;
        }
    }

    private static function requiresHostFilesystem(SearchStrategy $strategy): bool
    {
        return isset($strategy->requiresHostFs) && $strategy->requiresHostFs === true;
    }

    private static function isInternal(string $basename): bool
    {
        return str_starts_with($basename, '.strands-') || str_starts_with($basename, '.__strands_');
    }

    /** @return list<string> */
    private function listSandbox(string $directory, string $prefix = ''): array
    {
        if ($this->sandbox === null) {
            return [];
        }
        try {
            $files = $this->sandbox->listFiles($directory);
        } catch (SandboxPathNotFoundError) {
            return [];
        }
        $keys = [];
        foreach ($files as $file) {
            if (self::isInternal($file->name)) {
                continue;
            }
            $key = $prefix . $file->name;
            if ($file->isDir) {
                array_push($keys, ...$this->listSandbox(rtrim($directory, '/') . '/' . $file->name, $key . '/'));
            } else {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
