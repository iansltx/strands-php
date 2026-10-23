<?php

declare(strict_types=1);

namespace Strands\Harness;

final class ConfigValidationException extends \InvalidArgumentException
{
    /** @param non-empty-list<string> $issues Located by camelCase JSON path. */
    public function __construct(public readonly array $issues, ?\Throwable $previous = null)
    {
        parent::__construct("Invalid agent config:\n" . implode("\n", $issues), 0, $previous);
    }
}
