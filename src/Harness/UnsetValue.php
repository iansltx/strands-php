<?php

declare(strict_types=1);

namespace Strands\Harness;

/** Distinguishes an omitted SDK override from an explicitly supplied null. */
enum UnsetValue
{
    case Value;
}
