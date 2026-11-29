<?php

declare(strict_types=1);

namespace Strands\Hooks;

final class HookOrder
{
    public const int SDK_FIRST = -100;
    public const int INTERVENTION_OUTPUT = -90;
    public const int DEFAULT = 0;
    public const int INTERVENTION_INPUT = 90;
    public const int SDK_LAST = 100;

    private function __construct()
    {
    }
}
