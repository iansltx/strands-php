<?php

declare(strict_types=1);

namespace Strands\Harness\Internal;

/** @internal Lexical native-platform config paths; no filesystem existence checks or writes. */
final readonly class Paths
{
    private string $baseDir;

    /** @param array<string, string>|null $environment */
    public function __construct(?string $baseDir = null, private ?array $environment = null)
    {
        $cwd = getcwd();
        if ($cwd === false) {
            throw new \RuntimeException('Cannot resolve harness paths without a working directory.');
        }
        $this->baseDir = $this->resolveFrom($baseDir ?? $cwd, $cwd);
    }

    public function baseDir(): string
    {
        return $this->baseDir;
    }

    public function resolve(string $path): string
    {
        return $this->resolveFrom($path, $this->baseDir);
    }

    public function environment(string $name): ?string
    {
        if ($this->environment !== null) {
            return $this->environment[$name] ?? null;
        }
        $value = getenv($name);

        return $value === false ? null : $value;
    }

    private function resolveFrom(string $path, string $base): string
    {
        if ($path === '~' || str_starts_with($path, '~/')) {
            $home = $this->environment('HOME') ?? $this->environment('USERPROFILE');
            if ($home === null || $home === '') {
                throw new \InvalidArgumentException('Cannot expand ~ without HOME or USERPROFILE.');
            }
            $path = $home . substr($path, 1);
        }
        $windows = PHP_OS_FAMILY === 'Windows';
        if ($windows) {
            $path = str_replace('\\', '/', $path);
            $base = str_replace('\\', '/', $base);
        }
        if (!str_starts_with($path, '/') && !($windows && preg_match('~^[A-Za-z]:/~', $path) === 1)) {
            $path = $base . '/' . $path;
        }
        $prefix = '/';
        if ($windows && preg_match('~^([A-Za-z]:)/~', $path, $matches) === 1) {
            $prefix = $matches[1] . '/';
            $path = substr($path, 3);
        } elseif ($windows && str_starts_with($path, '//')) {
            $prefix = '//';
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        $resolved = $prefix . implode('/', $parts);

        return $windows ? str_replace('/', '\\', $resolved) : $resolved;
    }
}
