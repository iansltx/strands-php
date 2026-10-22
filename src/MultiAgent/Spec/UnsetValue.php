<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

/** @internal Distinguishes an omitted value from an explicitly supplied null. */
enum UnsetValue
{
    case Value;
}
