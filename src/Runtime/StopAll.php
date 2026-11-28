<?php

declare(strict_types=1);

namespace Strands\Runtime;

use Amp\Future;
use Throwable;

/** Sequential teardown that attempts every stop and retains every error. @internal */
final class StopAll
{
    /** @param iterable<array-key, callable(): mixed> $stops */
    public static function run(iterable $stops): void
    {
        $errors = [];
        foreach ($stops as $name => $stop) {
            try {
                $result = $stop();
                if ($result instanceof Future) {
                    $result->await();
                }
            } catch (Throwable $error) {
                $errors[] = new AggregateException([$name => $error]);
            }
        }
        if ($errors !== []) {
            // Keep the stop labels, including duplicate iterable keys, without replacing original exceptions.
            $failures = [];
            foreach ($errors as $index => $error) {
                foreach ($error->errors as $name => $failure) {
                    $failures[$index . ':' . $name] = $failure;
                }
            }
            throw new AggregateException($failures);
        }
    }
}
