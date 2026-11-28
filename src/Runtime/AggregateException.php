<?php

declare(strict_types=1);

namespace Strands\Runtime;

use RuntimeException;
use Throwable;

/** @internal */
final class AggregateException extends RuntimeException
{
    /** @param non-empty-array<array-key, Throwable> $errors */
    public function __construct(public readonly array $errors)
    {
        $messages = [];
        foreach ($errors as $name => $error) {
            $messages[] = $name . ': ' . $error::class . ': ' . $error->getMessage();
        }
        parent::__construct(implode('; ', $messages), 0, reset($errors));
    }

    /** Preserve original exception identity for a single failure, and never lose cleanup failures.
     * @param list<Throwable> $errors
     */
    public static function throwIfAny(array $errors): void
    {
        $unique = [];
        foreach ($errors as $error) {
            $nested = $error instanceof self ? $error->errors : [$error];
            foreach ($nested as $failure) {
                $unique[spl_object_id($failure)] = $failure;
            }
        }
        if (count($unique) === 1) {
            throw reset($unique);
        }
        if ($unique !== []) {
            throw new self(array_values($unique));
        }
    }
}
