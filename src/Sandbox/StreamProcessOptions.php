<?php

declare(strict_types=1);

namespace Strands\Sandbox;

use Strands\Agent\CancellationSignal;

final readonly class StreamProcessOptions
{
    /** @param array<string, string>|null $env Replaces the child environment; null inherits it. */
    public function __construct(
        public ?float $timeout = null,
        public ?string $enoentMessage = null,
        public ?string $cwd = null,
        public ?array $env = null,
        public ?string $input = null,
        public ?CancellationSignal $signal = null,
    ) {
        if ($timeout !== null && (!is_finite($timeout) || $timeout < 0)) {
            throw new \InvalidArgumentException('timeout must be a finite, non-negative number of seconds');
        }
    }
}
