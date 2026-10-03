<?php

declare(strict_types=1);

namespace Strands\Agent;

enum ConcurrentInvocationMode: string
{
    case Throw = 'throw';
    case UnsafeReentrant = 'unsafe_reentrant';
}
