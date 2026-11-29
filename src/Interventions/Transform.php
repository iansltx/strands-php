<?php

declare(strict_types=1);

namespace Strands\Interventions;

final readonly class Transform
{
    /** @param \Closure(): void $apply Capture the lifecycle event in the callback. */
    public function __construct(public \Closure $apply, public ?string $reason = null)
    {
    }
}
