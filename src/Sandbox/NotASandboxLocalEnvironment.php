<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Generator;
use Strands\Sandbox\Internal\Executable;
use Strands\Sandbox\Internal\WindowsShell;

/**
 * Executes directly on the host with NO SECURITY ISOLATION. Commands and file
 * operations have the full privileges of the PHP process. This is not a sandbox
 * or a security boundary; use an isolated backend when running untrusted code.
 *
 * Relative file paths use the host's current directory, not a previous execute() cwd.
 * Windows descendant cleanup is best effort while the root exists; surviving
 * descendants after root exit are not covered by a process-tree cleanup guarantee.
 */
final class NotASandboxLocalEnvironment extends AbstractSandbox
{
    public function __construct(private readonly ProcessRunner $runner = new StreamProcess())
    {
    }

    public function executeStreaming(string $command, ?ExecuteOptions $options = null): Generator
    {
        $options ??= new ExecuteOptions();
        $cwd = $options->cwd ?? self::currentDirectory();
        if (PHP_OS_FAMILY === 'Windows') {
            yield from $this->runner->stream('powershell.exe', WindowsShell::args($command), new StreamProcessOptions(
                timeout: $options->timeout,
                enoentMessage: 'PowerShell not found: powershell.exe is required to run commands on Windows',
                cwd: $cwd,
                env: WindowsShell::hostEnvWith(getenv(), $options->env),
                signal: $options->signal,
            ));
            return;
        }
        PosixShell::validateEnvKeys($options->env ?? []);
        yield from $this->runner->stream('sh', ['-c', $command], new StreamProcessOptions(
            timeout: $options->timeout,
            cwd: $cwd,
            env: $options->env === null ? null : array_replace(getenv(), $options->env),
            signal: $options->signal,
        ));
    }

    public function executeCodeStreaming(string $code, string $language, ?ExecuteOptions $options = null): Generator
    {
        PosixShell::validateLanguage($language);
        if (PHP_OS_FAMILY === 'Windows') {
            $options ??= new ExecuteOptions();
            yield from $this->runner->stream($language, [], new StreamProcessOptions(
                timeout: $options->timeout,
                enoentMessage: "Language interpreter not found: {$language}",
                cwd: $options->cwd ?? self::currentDirectory(),
                env: WindowsShell::hostEnvWith(getenv(), $options->env),
                input: $code,
                signal: $options->signal,
            ));
            return;
        }
        $eof = 'STRANDS_EOF_' . bin2hex(random_bytes(8));
        $encoded = base64_encode($code);
        yield from $this->executeStreaming("base64 -d << '{$eof}' | {$language}\n{$encoded}\n{$eof}", $options);
    }

    public function readFile(string $path): string
    {
        $fullPath = self::resolvePath($path);
        if (is_dir($fullPath)) {
            throw new SandboxError("Failed to read file (is a directory): {$path}");
        }
        $content = @file_get_contents($fullPath);
        if ($content === false) {
            throw self::fileError('read file', $path);
        }

        return $content;
    }

    public function writeFile(string $path, string $content): void
    {
        $fullPath = self::resolvePath($path);
        $directory = dirname($fullPath);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw self::fileError('create parent directory', $path);
        }
        $written = @file_put_contents($fullPath, $content);
        if ($written === false || $written !== strlen($content)) {
            throw self::fileError('write file', $path);
        }
    }

    public function removeFile(string $path): void
    {
        if (!@unlink(self::resolvePath($path))) {
            throw self::fileError('remove file', $path);
        }
    }

    public function listFiles(string $path): array
    {
        $fullPath = self::resolvePath($path);
        $entries = @scandir($fullPath);
        if ($entries === false) {
            $message = error_get_last()['message'] ?? 'I/O failure';
            if (self::isMissingPath($fullPath)) {
                throw new SandboxPathNotFoundError($path);
            }
            throw new SandboxError("Failed to list directory: {$path}: {$message}");
        }
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $entryPath = $fullPath . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $entryPath);
            $stat = @stat($entryPath);
            $files[] = $stat === false
                ? new FileInfo($entry)
                : new FileInfo($entry, ($stat['mode'] & 0170000) === 0040000, $stat['size']);
        }

        return $files;
    }

    /**
     * PHP exposes no filesystem errno, and scandir's second warning can report
     * errno 0 after an error handler runs. Prove absence using a readable parent
     * instead of interpreting localized warnings or mistaking EACCES for ENOENT.
     */
    private static function isMissingPath(string $path, int $links = 0): bool
    {
        $path = rtrim($path, PHP_OS_FAMILY === 'Windows' ? '/\\' : '/') ?: DIRECTORY_SEPARATOR;
        $originalPath = $path;
        if (function_exists('posix_pathconf')) {
            $maximum = @posix_pathconf(DIRECTORY_SEPARATOR, POSIX_PC_PATH_MAX);
            if (is_int($maximum) && $maximum > 0 && strlen($path) >= $maximum) {
                return false;
            }
        }
        while (true) {
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat !== false) {
                $kind = $stat['mode'] & 0170000;
                if ($kind === 0120000) {
                    $target = @readlink($path);
                    if ($target === false || $links >= 40) {
                        return false;
                    }
                    $resolved = Executable::isAbsolute($target) ? $target : dirname($path) . DIRECTORY_SEPARATOR . $target;

                    return self::isMissingPath($resolved, $links + 1);
                }

                // An existing non-directory component is ENOTDIR; an unreadable
                // directory exists and must retain its original I/O failure.
                return $kind !== 0040000;
            }
            $parent = dirname($path);
            if ($parent === $path) {
                return false;
            }
            $entries = @scandir($parent);
            if ($entries !== false) {
                // An invalid component is not evidence of an absent directory.
                // Preserve ENAMETOOLONG, including below an already missing parent.
                $maximum = function_exists('posix_pathconf') ? @posix_pathconf($parent, POSIX_PC_NAME_MAX) : 255;
                $components = PHP_OS_FAMILY === 'Windows'
                    ? preg_split('/[\\\\\\/]/', $originalPath)
                    : explode('/', $originalPath);
                foreach ($components ?: [] as $component) {
                    $length = strlen($component);
                    if (PHP_OS_FAMILY === 'Windows') {
                        // Windows component limits count UTF-16 units, not UTF-8 bytes.
                        $units = preg_replace('/[\x{10000}-\x{10ffff}]/u', 'xx', $component);
                        $length = $units === null ? false : preg_match_all('/./us', $units);
                    }
                    if ($length === false || (is_int($maximum) && $maximum > 0 && $length > $maximum)) {
                        return false;
                    }
                }

                return !in_array(basename($path), $entries, true);
            }
            $path = $parent;
        }
    }

    private static function resolvePath(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new \InvalidArgumentException('File paths must not contain NUL bytes');
        }

        return Executable::isAbsolute($path) ? $path : self::currentDirectory() . DIRECTORY_SEPARATOR . $path;
    }

    private static function currentDirectory(): string
    {
        return getcwd() ?: throw new SandboxError('Unable to determine the current working directory');
    }

    private static function fileError(string $operation, string $path): SandboxError
    {
        $message = error_get_last()['message'] ?? 'I/O failure';

        return new SandboxError("Failed to {$operation}: {$path}: {$message}");
    }
}
