<?php

declare(strict_types=1);

namespace Strands\Agent;

final class CancellationToken implements CancellationSignal
{
    private bool $cancelled = false;

    public function __construct(private readonly ?CancellationSignal $parent = null)
    {
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled || ($this->parent?->isCancelled() ?? false);
    }
}
