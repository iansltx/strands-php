<?php

declare(strict_types=1);

namespace Strands\Hooks;

interface HookProvider
{
    public function registerHooks(HookRegistry $registry): void;
}
