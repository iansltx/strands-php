<?php

declare(strict_types=1);

namespace Strands\Agent;

interface CancellationSignal
{
    public function isCancelled(): bool;
}
