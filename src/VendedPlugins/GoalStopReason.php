<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

/**
 * Why a goal run ended.
 *
 * Ported from the upstream `GoalStopReason` Literal.
 */
enum GoalStopReason: string
{
    case Satisfied = 'satisfied';
    case MaxAttempts = 'max_attempts';
    case Timeout = 'timeout';
}
