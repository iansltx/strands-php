<?php

declare(strict_types=1);

namespace Strands\Sandbox\Internal;

use Strands\Sandbox\SandboxError;

/** @internal Resolve before spawning so missing binaries are not confused with an application's exit 127. */
final class Executable
{
    /** @param array<string, string>|null $env */
    public static function resolve(string $program, ?string $cwd, ?array $env): ?string
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $cwd ??= getcwd() ?: throw new SandboxError('Unable to determine the current working directory');
        if (!self::isAbsolute($cwd)) {
            $cwd = (getcwd() ?: throw new SandboxError('Unable to determine the current working directory'))
                . DIRECTORY_SEPARATOR . $cwd;
        }
        $path = $env === null ? getenv('PATH') : ($env['PATH'] ?? null);
        $extensions = [''];
        if ($windows) {
            $environment = $env ?? getenv();
            foreach ($environment as $key => $value) {
                if (strcasecmp($key, 'PATH') === 0) {
                    $path = $value;
                }
            }
            if (pathinfo($program, PATHINFO_EXTENSION) === '') {
                $extensions = ['.exe', '.com', '.bat', '.cmd'];
            }
        }
        $hasSeparator = str_contains($program, '/') || ($windows && str_contains($program, '\\'));
        $directories = $hasSeparator ? [''] : explode(PATH_SEPARATOR, is_string($path) ? $path : '/usr/bin:/bin');
        $notExecutable = false;
        foreach ($directories as $directory) {
            $candidate = $directory === '' ? $program : $directory . DIRECTORY_SEPARATOR . $program;
            if (!self::isAbsolute($candidate)) {
                $candidate = $cwd . DIRECTORY_SEPARATOR . $candidate;
            }
            foreach ($extensions as $extension) {
                $file = $candidate . $extension;
                if (is_file($file)) {
                    if (!$windows && !is_executable($file)) {
                        $notExecutable = true;
                        continue;
                    }

                    return $file;
                }
                $notExecutable = $notExecutable || is_dir($file);
            }
        }
        if ($notExecutable) {
            throw new SandboxError("Program is not executable: {$program}");
        }

        return null;
    }

    public static function isAbsolute(string $path): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return str_starts_with($path, '/');
        }

        return str_starts_with($path, '/') || str_starts_with($path, '\\')
            || preg_match('/\A[a-zA-Z]:[\\\\\/]/', $path) === 1;
    }
}
