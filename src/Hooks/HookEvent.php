<?php

declare(strict_types=1);

namespace Strands\Hooks;

abstract class HookEvent
{
    public function shouldReverseCallbacks(): bool
    {
        return false;
    }
}
