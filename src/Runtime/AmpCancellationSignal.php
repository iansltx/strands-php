<?php

declare(strict_types=1);

namespace Strands\Runtime;

use Amp\Cancellation;
use Strands\Agent\CancellationSignal;

/** @internal Presents a structured task's cancellation to existing tool callbacks. */
final readonly class AmpCancellationSignal implements CancellationSignal
{
    public function __construct(private Cancellation $cancellation)
    {
    }

    public function isCancelled(): bool
    {
        return $this->cancellation->isRequested();
    }

    public function cancellation(): Cancellation
    {
        return $this->cancellation;
    }
}
