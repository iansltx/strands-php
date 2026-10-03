<?php

declare(strict_types=1);

namespace Strands\Memory;

/**
 * Raised when one or more memory store operations fail.
 */
final class AggregateMemoryException extends \RuntimeException
{
    /**
     * @param list<\Throwable> $errors the underlying exceptions that caused this aggregate failure
     * @param string|null $message a human-readable description of the aggregate failure;
     *        defaults to a joined summary of the individual error messages
     */
    public function __construct(public readonly array $errors, ?string $message = null)
    {
        parent::__construct($message ?? 'Memory writes failed: ' . implode('; ', array_map(
            static fn(\Throwable $error): string => $error->getMessage(),
            $errors
        )));
    }
}
