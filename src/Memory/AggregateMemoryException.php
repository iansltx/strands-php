<?php

declare(strict_types=1);

namespace Strands\Memory;

final class AggregateMemoryException extends \RuntimeException
{
    /** @param list<\Throwable> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Memory writes failed: ' . implode('; ', array_map(
            static fn(\Throwable $error): string => $error->getMessage(),
            $errors
        )));
    }
}
