<?php

declare(strict_types=1);

namespace Strands\Telemetry;

/** An explicitly detached scope; never inherited implicitly by a new Fiber. */
final class TelemetryScope
{
    private bool $active = true;

    public function __construct(public readonly ?TelemetryContext $context)
    {
    }

    public function detach(): void
    {
        $this->active = false;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}
