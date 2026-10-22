<?php

declare(strict_types=1);

namespace Strands\Sandbox\Internal;

use InvalidArgumentException;

/** @internal Common validation before passing values to an injected or native runner. */
final class RemoteSandboxArguments
{
    public static function validate(string $value, string $name, bool $allowEmpty = true): void
    {
        if (!$allowEmpty && $value === '') {
            throw new InvalidArgumentException("{$name} must not be empty");
        }
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException("{$name} must not contain NUL bytes");
        }
    }
}
