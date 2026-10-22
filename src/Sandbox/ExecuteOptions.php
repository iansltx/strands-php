<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use InvalidArgumentException;
use Strands\Agent\CancellationSignal;

final readonly class ExecuteOptions
{
    /**
     * @param float|null $timeout Maximum wall-clock time in seconds; null means no timeout.
     * @param array<string, string>|null $env Overrides applied on top of the host environment.
     */
    public function __construct(
        public ?float $timeout = null,
        public ?string $cwd = null,
        public ?array $env = null,
        public ?CancellationSignal $signal = null,
    ) {
        if ($timeout !== null && (!is_finite($timeout) || $timeout < 0)) {
            throw new InvalidArgumentException('timeout must be a finite, non-negative number of seconds');
        }
    }
}
