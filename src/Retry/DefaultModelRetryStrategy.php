<?php

declare(strict_types=1);

namespace Strands\Retry;

use Strands\Exceptions\ModelNetworkError;
use Strands\Exceptions\ModelThrottledError;
use Strands\Exceptions\ThrottledException;

final class DefaultModelRetryStrategy extends ModelRetryStrategy
{
    /** @param callable(int): void|null $sleep */
    public function __construct(?callable $sleep = null)
    {
        parent::__construct(
            new ExponentialBackoffConfig(
                maxAttempts: 6,
                initialDelayMs: 4_000,
                maxDelayMs: 240_000,
                multiplier: 2.0,
            ),
            $sleep,
            static fn(\Throwable $exception): bool => $exception instanceof ThrottledException
                || $exception instanceof ModelThrottledError || $exception instanceof ModelNetworkError,
        );
    }
}
