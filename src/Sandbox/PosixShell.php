<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use InvalidArgumentException;

final class PosixShell
{
    public const string LANGUAGE_PATTERN = '/\A[a-zA-Z0-9._-]+\z/';
    public const string ENV_KEY_PATTERN = '/\A[a-zA-Z_][a-zA-Z0-9_]*\z/';

    public static function shellQuote(string $value): string
    {
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException('Shell arguments must not contain NUL bytes');
        }

        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /** Quoting alone does not prevent an operand beginning with '-' becoming an option. */
    public static function quotePath(string $path): string
    {
        return self::shellQuote(str_starts_with($path, '-') ? './' . $path : $path);
    }

    public static function validateLanguage(string $language): void
    {
        if (preg_match(self::LANGUAGE_PATTERN, $language) !== 1) {
            throw new InvalidArgumentException("language parameter contains invalid characters: {$language}");
        }
    }

    /** @param array<string, string> $env */
    public static function validateEnvKeys(array $env): void
    {
        foreach ($env as $key => $value) {
            if (!is_string($key) || preg_match(self::ENV_KEY_PATTERN, $key) !== 1) {
                throw new InvalidArgumentException("Invalid environment variable name: {$key}");
            }
            if (!is_string($value) || str_contains($value, "\0")) {
                throw new InvalidArgumentException("Invalid environment variable value for: {$key}");
            }
        }
    }

    /** @param array<string, string>|null $env */
    public static function buildShellEnvPrefix(?array $env = null): string
    {
        if ($env === null || $env === []) {
            return '';
        }
        self::validateEnvKeys($env);
        $assignments = [];
        foreach ($env as $key => $value) {
            $assignments[] = $key . '=' . self::shellQuote($value);
        }

        // export reaches every pipeline stage, unlike an `env KEY=value` command prefix.
        return 'export ' . implode(' ', $assignments) . ' && ';
    }
}
