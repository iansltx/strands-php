<?php

declare(strict_types=1);

namespace Strands\Retry;

final readonly class ExponentialBackoffConfig
{
    public function __construct(
        public int $maxAttempts = 3,
        public int $initialDelayMs = 100,
        public int $maxDelayMs = 2_000,
        public float $multiplier = 2.0,
    ) {
        if ($this->maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be at least 1.');
        }

        if ($this->initialDelayMs < 0) {
            throw new \InvalidArgumentException('initialDelayMs cannot be negative.');
        }

        if ($this->maxDelayMs < $this->initialDelayMs) {
            throw new \InvalidArgumentException('maxDelayMs must be greater than or equal to initialDelayMs.');
        }

        if ($this->multiplier < 1.0) {
            throw new \InvalidArgumentException('multiplier must be greater than or equal to 1.0.');
        }
    }

    public function delayForAttempt(int $attempt): int
    {
        if ($attempt < 1) {
            throw new \InvalidArgumentException('attempt must be at least 1.');
        }

        if ($this->initialDelayMs === 0) {
            return 0;
        }

        $delay = $this->initialDelayMs * ($this->multiplier ** ($attempt - 1));

        return min($this->maxDelayMs, (int) round($delay));
    }
}
