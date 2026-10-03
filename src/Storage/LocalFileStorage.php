<?php

declare(strict_types=1);

namespace Strands\Storage;

use Strands\Storage\Search\KeywordSearchStrategy;
use Strands\Storage\Search\SearchStrategy;

final class LocalFileStorage extends AbstractStorage
{
    public readonly string $baseDirectory;

    public function __construct(string $baseDirectory, SearchStrategy $searchStrategy = new KeywordSearchStrategy())
    {
        parent::__construct($searchStrategy);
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
        if (!is_file($path)) {
            return null;
        }
        $data = file_get_contents($path);
        if ($data === false) {
            throw new StorageError('Unable to read storage file.');
        }

        return $data;
    }

    public function delete(string $key): void
    {
        $path = $this->path(StorageKey::normalize($key));
        if (is_file($path) && !unlink($path)) {
            throw new StorageError('Unable to delete storage file.');
        }
    }

    /** @return list<string> */
    public function list(string $query = ''): array
    {
        $this->assertBaseDirectory();
        $prefix = StorageKey::prefix($query);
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
            if (str_starts_with($key, $prefix) && !str_starts_with(basename($key), '.strands-')) {
                $keys[] = $key;
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    private function path(string $key): string
    {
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
        clearstatcache(true, $this->baseDirectory);
        if (is_link($this->baseDirectory)) {
            throw new StorageError('Storage base directory must not be replaced by a symlink.');
        }
    }
}
