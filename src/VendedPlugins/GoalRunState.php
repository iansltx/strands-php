<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Agent\Snapshot;

/**
 * Single source of truth for an in-progress or just-finished goal run.
 *
 * Ported from the upstream `_RunState` dataclass; mutable by design because the plugin writes to
 * it from successive hook callbacks.
 */
final class GoalRunState
{
    /** @var list<GoalAttempt> */
    public array $attempts = [];

    public ?GoalResult $result = null;

    public bool $resumed = false;

    public ?Snapshot $initialSnapshot = null;

    public function __construct(public float $startTime)
    {
    }
}
